"""Build the ITI ERP E2E QA Master Plan and Scenario Suite (DOCX)."""
from __future__ import annotations

from collections import Counter, defaultdict
from pathlib import Path

from docx import Document
from docx.enum.section import WD_ORIENT, WD_SECTION
from docx.enum.table import WD_CELL_VERTICAL_ALIGNMENT, WD_ROW_HEIGHT_RULE, WD_TABLE_ALIGNMENT
from docx.enum.text import WD_ALIGN_PARAGRAPH, WD_BREAK, WD_LINE_SPACING, WD_TAB_ALIGNMENT
from docx.opc.constants import RELATIONSHIP_TYPE as RT
from docx.oxml import OxmlElement
from docx.oxml.ns import qn
from docx.shared import Cm, Pt, RGBColor

import cases_admission as ca
import cases_auth_core_acad as caca
import cases_exam_cert as cec
import cases_fees as cf
import cases_sidh as cs
import cases_stu_sec_rpt_ops_ux as css
import content_sources as content

WORKSPACE = Path(__file__).resolve().parents[3]
OUT_DIR = WORKSPACE / "ITI_ERP_QA_v1.0"
OUT_DIR.mkdir(parents=True, exist_ok=True)
DOCX_PATH = OUT_DIR / "ITI_ERP_E2E_QA_Master_Plan_and_Scenario_Suite_v1.0.docx"
CASES = caca.CASES + ca.CASES + cs.CASES + cf.CASES + cec.CASES + css.CASES

NAVY = "0B1F33"
TEAL = "0F766E"
TEAL_DARK = "0B5953"
TEAL_LIGHT = "DDEFEA"
PALE_TEAL = "EFF8F6"
GOLD = "B7791F"
GOLD_LIGHT = "FBEDD4"
INK = "172B4D"
SLATE = "475467"
LINE = "D0D5DD"
PALE = "F5F7FA"
RED = "B42318"
RED_LIGHT = "FEE4E2"
GREEN = "067647"
GREEN_LIGHT = "DCFAE6"
AMBER = "B54708"
AMBER_LIGHT = "FEF0C7"
BLUE = "1D4ED8"
WHITE = "FFFFFF"

TITLE_FONT = "Calibri"
BODY_FONT = "Calibri"


def C(hex_color):
    return RGBColor.from_string(hex_color)


def apply_cell_shading(cell, fill):
    tcPr = cell._tc.get_or_add_tcPr()
    shd = tcPr.find(qn("w:shd"))
    if shd is None:
        shd = OxmlElement("w:shd")
        tcPr.append(shd)
    shd.set(qn("w:fill"), fill)
    shd.set(qn("w:val"), "clear")


def set_cell_borders(cell, **kwargs):
    """kwargs: top/bottom/left/right = dict(sz, color, val)."""
    tc = cell._tc
    tcPr = tc.get_or_add_tcPr()
    tcBorders = tcPr.first_child_found_in("w:tcBorders")
    if tcBorders is None:
        tcBorders = OxmlElement("w:tcBorders")
        tcPr.append(tcBorders)
    for edge in ("top", "left", "bottom", "right", "insideH", "insideV"):
        if edge in kwargs:
            tag = "w:" + edge
            element = tcBorders.find(qn(tag))
            if element is None:
                element = OxmlElement(tag)
                tcBorders.append(element)
            for key in ["sz", "val", "color", "space"]:
                if key in kwargs[edge]:
                    element.set(qn("w:" + key), str(kwargs[edge][key]))


def set_cell_margins(cell, top=60, start=80, bottom=60, end=80):
    tc = cell._tc
    tcPr = tc.get_or_add_tcPr()
    tcMar = tcPr.first_child_found_in("w:tcMar")
    if tcMar is None:
        tcMar = OxmlElement("w:tcMar")
        tcPr.append(tcMar)
    for m, v in (("top", top), ("start", start), ("bottom", bottom), ("end", end)):
        node = tcMar.find(qn("w:" + m))
        if node is None:
            node = OxmlElement("w:" + m)
            tcMar.append(node)
        node.set(qn("w:w"), str(v))
        node.set(qn("w:type"), "dxa")


def set_table_borders(table, color=LINE, size=4):
    tbl = table._tbl
    tblPr = tbl.tblPr
    borders = tblPr.first_child_found_in("w:tblBorders")
    if borders is None:
        borders = OxmlElement("w:tblBorders")
        tblPr.append(borders)
    for edge in ("top", "left", "bottom", "right", "insideH", "insideV"):
        el = borders.find(qn("w:" + edge))
        if el is None:
            el = OxmlElement("w:" + edge)
            borders.append(el)
        el.set(qn("w:val"), "single")
        el.set(qn("w:sz"), str(size))
        el.set(qn("w:space"), "0")
        el.set(qn("w:color"), color)


def set_repeat_table_header(row):
    trPr = row._tr.get_or_add_trPr()
    tblHeader = OxmlElement("w:tblHeader")
    tblHeader.set(qn("w:val"), "true")
    trPr.append(tblHeader)


def prevent_row_split(row):
    trPr = row._tr.get_or_add_trPr()
    cantSplit = OxmlElement("w:cantSplit")
    cantSplit.set(qn("w:val"), "true")
    trPr.append(cantSplit)


def shade_paragraph(paragraph, fill):
    pPr = paragraph._p.get_or_add_pPr()
    shd = OxmlElement("w:shd")
    shd.set(qn("w:val"), "clear")
    shd.set(qn("w:color"), "auto")
    shd.set(qn("w:fill"), fill)
    pPr.append(shd)


def add_bottom_border(paragraph, color=GOLD, sz=18, space=1):
    pPr = paragraph._p.get_or_add_pPr()
    pBdr = pPr.find(qn("w:pBdr"))
    if pBdr is None:
        pBdr = OxmlElement("w:pBdr")
        pPr.append(pBdr)
    bottom = OxmlElement("w:bottom")
    bottom.set(qn("w:val"), "single")
    bottom.set(qn("w:sz"), str(sz))
    bottom.set(qn("w:space"), str(space))
    bottom.set(qn("w:color"), color)
    pBdr.append(bottom)


def add_left_border(paragraph, color=GOLD, sz=24, space=8):
    pPr = paragraph._p.get_or_add_pPr()
    pBdr = pPr.find(qn("w:pBdr"))
    if pBdr is None:
        pBdr = OxmlElement("w:pBdr")
        pPr.append(pBdr)
    left = OxmlElement("w:left")
    left.set(qn("w:val"), "single")
    left.set(qn("w:sz"), str(sz))
    left.set(qn("w:space"), str(space))
    left.set(qn("w:color"), color)
    pBdr.append(left)


def add_field_run(paragraph, instr, size=8, color=SLATE, bold=False):
    run = paragraph.add_run()
    run.font.name = BODY_FONT
    run.font.size = Pt(size)
    run.font.color.rgb = C(color)
    run.bold = bold
    r = run._r
    fld_begin = OxmlElement("w:fldChar")
    fld_begin.set(qn("w:fldCharType"), "begin")
    it = OxmlElement("w:instrText")
    it.set(qn("xml:space"), "preserve")
    it.text = f" {instr} "
    fld_sep = OxmlElement("w:fldChar")
    fld_sep.set(qn("w:fldCharType"), "separate")
    t = OxmlElement("w:t")
    t.text = "1"
    fld_end = OxmlElement("w:fldChar")
    fld_end.set(qn("w:fldCharType"), "end")
    r.append(fld_begin)
    r.append(it)
    r.append(fld_sep)
    r.append(t)
    r.append(fld_end)
    return run


def set_run_font(run, name=BODY_FONT, size=None, color=None, bold=None, italic=None):
    run.font.name = name
    rPr = run._element.get_or_add_rPr()
    rFonts = rPr.rFonts
    if rFonts is None:
        rFonts = OxmlElement("w:rFonts")
        rPr.insert(0, rFonts)
    rFonts.set(qn("w:ascii"), name)
    rFonts.set(qn("w:hAnsi"), name)
    rFonts.set(qn("w:eastAsia"), name)
    rFonts.set(qn("w:cs"), name)
    if size is not None:
        run.font.size = Pt(size)
    if color is not None:
        run.font.color.rgb = C(color)
    if bold is not None:
        run.bold = bold
    if italic is not None:
        run.italic = italic


def add_hyperlink(paragraph, text, url, size=8.3, color=BLUE, underline=True, bold=False):
    part = paragraph.part
    r_id = part.relate_to(url, RT.HYPERLINK, is_external=True)
    hyperlink = OxmlElement("w:hyperlink")
    hyperlink.set(qn("r:id"), r_id)
    new_run = OxmlElement("w:r")
    rPr = OxmlElement("w:rPr")
    rFonts = OxmlElement("w:rFonts")
    for attr in ("w:ascii", "w:hAnsi", "w:eastAsia", "w:cs"):
        rFonts.set(qn(attr), BODY_FONT)
    rPr.append(rFonts)
    c = OxmlElement("w:color")
    c.set(qn("w:val"), color)
    rPr.append(c)
    if underline:
        u = OxmlElement("w:u")
        u.set(qn("w:val"), "single")
        rPr.append(u)
    sz = OxmlElement("w:sz")
    sz.set(qn("w:val"), str(int(size * 2)))
    rPr.append(sz)
    if bold:
        rPr.append(OxmlElement("w:b"))
    new_run.append(rPr)
    t = OxmlElement("w:t")
    t.set(qn("xml:space"), "preserve")
    t.text = text
    new_run.append(t)
    hyperlink.append(new_run)
    paragraph._p.append(hyperlink)
    return hyperlink


def set_col_widths(table, widths_cm):
    table.autofit = False
    table.alignment = WD_TABLE_ALIGNMENT.CENTER
    for row in table.rows:
        for idx, width in enumerate(widths_cm):
            row.cells[idx].width = Cm(width)
    # Also set gridCol widths for LibreOffice's benefit.
    grid = table._tbl.tblGrid
    for idx, w in enumerate(widths_cm):
        if idx < len(grid.gridCol_lst):
            grid.gridCol_lst[idx].set(qn("w:w"), str(int(w * 567)))


def style_table_text(table, size=8.5, header_size=None, body_color=INK, header_color=WHITE,
                     first_col_bold=False, header_fill=TEAL):
    header_size = header_size or size
    for r_idx, row in enumerate(table.rows):
        prevent_row_split(row)
        for c_idx, cell in enumerate(row.cells):
            cell.vertical_alignment = WD_CELL_VERTICAL_ALIGNMENT.CENTER if r_idx == 0 else WD_CELL_VERTICAL_ALIGNMENT.TOP
            set_cell_margins(cell)
            for p in cell.paragraphs:
                p.paragraph_format.space_after = Pt(0)
                p.paragraph_format.space_before = Pt(0)
                p.paragraph_format.line_spacing = 1.0
                for run in p.runs:
                    set_run_font(run, BODY_FONT, header_size if r_idx == 0 else size,
                                 header_color if r_idx == 0 else body_color,
                                 True if r_idx == 0 or (first_col_bold and c_idx == 0) else None)
            if r_idx == 0:
                apply_cell_shading(cell, header_fill)
    set_repeat_table_header(table.rows[0])
    set_table_borders(table)


def add_table(doc, headers, rows, widths_cm, *, size=8.5, header_size=None, first_col_bold=False,
              header_fill=TEAL, alt=True, first_col_color=None, align_center_cols=None):
    table = doc.add_table(rows=1, cols=len(headers))
    table.style = "Table Grid"
    hdr = table.rows[0].cells
    for i, h in enumerate(headers):
        hdr[i].text = str(h)
    for r_idx, row in enumerate(rows):
        cells = table.add_row().cells
        for i, val in enumerate(row):
            cells[i].text = "" if val is None else str(val)
    set_col_widths(table, widths_cm)
    style_table_text(table, size=size, header_size=header_size, first_col_bold=first_col_bold,
                     header_fill=header_fill)
    for r_idx, row in enumerate(table.rows):
        if r_idx == 0:
            continue
        for c_idx, cell in enumerate(row.cells):
            if alt and r_idx % 2 == 0:
                apply_cell_shading(cell, PALE)
            if first_col_color and c_idx == 0:
                for p in cell.paragraphs:
                    for run in p.runs:
                        run.font.color.rgb = C(first_col_color)
                        run.bold = True
            if align_center_cols and c_idx in align_center_cols:
                for p in cell.paragraphs:
                    p.alignment = WD_ALIGN_PARAGRAPH.CENTER
    return table


def body(doc, text="", *, size=10, color=INK, bold=False, italic=False, space_after=4, keep_with_next=False,
         align=None):
    p = doc.add_paragraph()
    p.paragraph_format.space_after = Pt(space_after)
    p.paragraph_format.line_spacing = 1.08
    if keep_with_next:
        p.paragraph_format.keep_with_next = True
    if align is not None:
        p.alignment = align
    run = p.add_run(text)
    set_run_font(run, BODY_FONT, size, color, bold, italic)
    return p


def label_value(doc, label, value, *, label_color=TEAL, size=9.5, space_after=2):
    p = doc.add_paragraph()
    p.paragraph_format.space_after = Pt(space_after)
    p.paragraph_format.line_spacing = 1.05
    r1 = p.add_run(label + "  ")
    set_run_font(r1, BODY_FONT, size, label_color, True)
    r2 = p.add_run(value)
    set_run_font(r2, BODY_FONT, size, INK)
    return p


def bullet(doc, text, level=0, size=10):
    p = doc.add_paragraph(style="List Bullet" if level == 0 else "List Bullet 2")
    p.paragraph_format.space_after = Pt(3)
    p.paragraph_format.line_spacing = 1.05
    if "•" in p.text:
        pass
    r = p.add_run(text)
    set_run_font(r, BODY_FONT, size, INK)
    return p


def numbered(doc, text, size=10):
    p = doc.add_paragraph(style="List Number")
    p.paragraph_format.space_after = Pt(3)
    p.paragraph_format.line_spacing = 1.05
    r = p.add_run(text)
    set_run_font(r, BODY_FONT, size, INK)
    return p


def callout(doc, title, lines, *, fill=AMBER_LIGHT, accent=GOLD, title_color=AMBER,
            body_size=9.5, width_cm=17.4, body_color=INK):
    table = doc.add_table(rows=1, cols=1)
    table.alignment = WD_TABLE_ALIGNMENT.CENTER
    cell = table.cell(0, 0)
    cell.width = Cm(width_cm)
    trPr = table.rows[0]._tr.get_or_add_trPr()
    cantSplit = OxmlElement("w:cantSplit")
    cantSplit.set(qn("w:val"), "true")
    trPr.append(cantSplit)
    apply_cell_shading(cell, fill)
    set_cell_margins(cell, top=100, bottom=100, start=150, end=150)
    set_table_borders(table, color=fill, size=2)
    tcPr = cell._tc.get_or_add_tcPr()
    borders = OxmlElement("w:tcBorders")
    for edge in ("top", "bottom", "right"):
        el = OxmlElement("w:" + edge)
        el.set(qn("w:val"), "nil")
        borders.append(el)
    left = OxmlElement("w:left")
    left.set(qn("w:val"), "single")
    left.set(qn("w:sz"), "28")
    left.set(qn("w:color"), accent)
    borders.append(left)
    existing = tcPr.first_child_found_in("w:tcBorders")
    if existing is not None:
        tcPr.remove(existing)
    tcPr.append(borders)
    p = cell.paragraphs[0]
    p.paragraph_format.space_after = Pt(3)
    if title:
        r = p.add_run(title.upper())
        set_run_font(r, BODY_FONT, 8.5, title_color, True)
    first = not bool(title)
    for i, line in enumerate(lines):
        pp = p if first and i == 0 else cell.add_paragraph()
        pp.paragraph_format.space_after = Pt(2)
        pp.paragraph_format.line_spacing = 1.04
        rr = pp.add_run(line)
        set_run_font(rr, BODY_FONT, body_size, body_color)
    doc.add_paragraph().paragraph_format.space_after = Pt(0)
    return table


def add_heading(doc, text, level=1):
    p = doc.add_heading(level=level)
    p.paragraph_format.keep_with_next = True
    r = p.add_run(text)
    if level == 1:
        set_run_font(r, TITLE_FONT, 19, NAVY, True)
        p.paragraph_format.space_before = Pt(4)
        p.paragraph_format.space_after = Pt(8)
        add_bottom_border(p, color=TEAL, sz=10, space=4)
    elif level == 2:
        set_run_font(r, TITLE_FONT, 13.5, TEAL_DARK, True)
        p.paragraph_format.space_before = Pt(11)
        p.paragraph_format.space_after = Pt(4)
    else:
        set_run_font(r, TITLE_FONT, 10.5, NAVY, True)
        p.paragraph_format.space_before = Pt(7)
        p.paragraph_format.space_after = Pt(2)
    return p


def add_page_number_footer(section, first_page_blank=False):
    section.footer.is_linked_to_previous = False
    footer = section.footer
    p = footer.paragraphs[0]
    p.alignment = WD_ALIGN_PARAGRAPH.CENTER
    p.paragraph_format.space_before = Pt(2)
    r = p.add_run("ITI ERP  •  E2E QA Master Plan & Scenario Suite v1.0  •  Controlled QA baseline  •  22 Dec 2026  •  Page ")
    set_run_font(r, BODY_FONT, 8, SLATE)
    add_field_run(p, "PAGE", size=8, color=SLATE)
    r = p.add_run(" of ")
    set_run_font(r, BODY_FONT, 8, SLATE)
    add_field_run(p, "NUMPAGES", size=8, color=SLATE)
    section.header.is_linked_to_previous = False
    h = section.header.paragraphs[0]
    h.paragraph_format.space_after = Pt(2)
    h.alignment = WD_ALIGN_PARAGRAPH.RIGHT
    hr = h.add_run("ITI ERP  |  END-TO-END QA MASTER PLAN & SCENARIO SUITE")
    set_run_font(hr, BODY_FONT, 7.5, SLATE, True)
    add_bottom_border(h, color=LINE, sz=6, space=3)


def new_section(doc, landscape=False):
    sec = doc.add_section(WD_SECTION.NEW_PAGE)
    if landscape:
        sec.orientation = WD_ORIENT.LANDSCAPE
        sec.page_width, sec.page_height = Cm(29.7), Cm(21.0)
        sec.left_margin = sec.right_margin = Cm(0.85)
        sec.top_margin = Cm(1.25)
        sec.bottom_margin = Cm(1.1)
    else:
        sec.orientation = WD_ORIENT.PORTRAIT
        sec.page_width, sec.page_height = Cm(21.0), Cm(29.7)
        sec.left_margin = sec.right_margin = Cm(1.80)
        sec.top_margin = Cm(1.65)
        sec.bottom_margin = Cm(1.55)
        sec.header_distance = Cm(0.65)
        sec.footer_distance = Cm(0.6)
    return sec


def add_kpi_cards(doc, metrics, cols=3):
    rows = (len(metrics) + cols - 1) // cols
    table = doc.add_table(rows=rows * 2, cols=cols)
    table.alignment = WD_TABLE_ALIGNMENT.CENTER
    table.autofit = False
    width = 17.4 / cols
    for i, (num, label) in enumerate(metrics):
        rr = (i // cols) * 2
        cc = i % cols
        top = table.cell(rr, cc)
        bottom = table.cell(rr + 1, cc)
        top.merge(bottom)
        cell = table.cell(rr, cc)
        cell.width = Cm(width)
        apply_cell_shading(cell, PALE_TEAL)
        set_cell_margins(cell, top=100, bottom=100, start=100, end=100)
        p = cell.paragraphs[0]
        p.alignment = WD_ALIGN_PARAGRAPH.LEFT
        p.paragraph_format.space_after = Pt(0)
        r = p.add_run(str(num))
        set_run_font(r, TITLE_FONT, 21, TEAL, True)
        p2 = cell.add_paragraph()
        p2.paragraph_format.space_after = Pt(0)
        r2 = p2.add_run(label)
        set_run_font(r2, BODY_FONT, 8.5, SLATE, True)
    # remove duplicate cell references created by merge from row iteration; shaded borders drawn per unique cells
    seen = set()
    for row in table.rows:
        for cell in row.cells:
            if id(cell._tc) in seen:
                continue
            seen.add(id(cell._tc))
            set_cell_borders(cell, top={"val": "single", "sz": 4, "color": LINE},
                             bottom={"val": "single", "sz": 4, "color": LINE},
                             left={"val": "single", "sz": 4, "color": LINE},
                             right={"val": "single", "sz": 4, "color": LINE})
    set_col_widths(table, [width] * cols)
    return table


# ---------------------------------------------------------------------------
# Document-level setup and front matter
# ---------------------------------------------------------------------------

def setup_styles(doc):
    styles = doc.styles
    normal = styles["Normal"]
    normal.font.name = BODY_FONT
    normal.font.size = Pt(10)
    normal.font.color.rgb = C(INK)
    rpr = normal.element.get_or_add_rPr()
    rfonts = rpr.rFonts
    if rfonts is None:
        rfonts = OxmlElement("w:rFonts")
        rpr.insert(0, rfonts)
    for attr in ("w:ascii", "w:hAnsi", "w:eastAsia", "w:cs"):
        rfonts.set(qn(attr), BODY_FONT)
    normal.paragraph_format.space_after = Pt(4)
    normal.paragraph_format.line_spacing = 1.08
    for s in ("List Bullet", "List Bullet 2", "List Number"):
        st = styles[s]
        st.font.name = BODY_FONT
        st.font.size = Pt(10)
        st.font.color.rgb = C(INK)
    for name in ("Heading 1", "Heading 2", "Heading 3"):
        st = styles[name]
        st.font.name = TITLE_FONT
        st.font.color.rgb = C(NAVY if name == "Heading 1" else TEAL_DARK)


def build_cover(doc, section):
    for _ in range(2):
        p = doc.add_paragraph()
        p.paragraph_format.space_after = Pt(0)
        p.paragraph_format.line_spacing = 1.0
    p = doc.add_paragraph()
    p.paragraph_format.space_after = Pt(14)
    r = p.add_run("CONTROLLED QA BASELINE   /   VERSION 1.0   /   22 DECEMBER 2026")
    set_run_font(r, BODY_FONT, 8.5, TEAL, True)
    p = doc.add_paragraph()
    p.paragraph_format.space_after = Pt(0)
    p.paragraph_format.line_spacing = 0.96
    r = p.add_run("End-to-End QA")
    set_run_font(r, TITLE_FONT, 33, NAVY, True)
    p = doc.add_paragraph()
    p.paragraph_format.space_after = Pt(14)
    p.paragraph_format.line_spacing = 0.96
    r = p.add_run("Master Plan &\nScenario Suite")
    set_run_font(r, TITLE_FONT, 33, NAVY, True)
    p = doc.add_paragraph()
    p.paragraph_format.space_after = Pt(18)
    add_bottom_border(p, color=GOLD, sz=28, space=2)
    p = doc.add_paragraph()
    p.paragraph_format.space_after = Pt(6)
    r = p.add_run("ITI ERP  |  Industrial Training Institute Enterprise Resource Planning")
    set_run_font(r, TITLE_FONT, 15, TEAL_DARK, True)
    p = doc.add_paragraph()
    p.paragraph_format.space_after = Pt(30)
    r = p.add_run("Regulatory-aligned assurance for the Bihar private-ITI Craftsmen Training Scheme (CTS) workflow\nDGT  •  MSDE  •  NCVT / NCVET  •  Skill India Digital Hub (SIDH)  •  Bihar State")
    set_run_font(r, BODY_FONT, 10.5, SLATE)
    # main positioning strip
    strip = doc.add_table(rows=1, cols=1)
    strip.alignment = WD_TABLE_ALIGNMENT.LEFT
    cell = strip.cell(0, 0)
    apply_cell_shading(cell, TEAL)
    set_cell_margins(cell, top=150, bottom=150, start=170, end=170)
    p = cell.paragraphs[0]
    p.paragraph_format.space_after = Pt(0)
    r = p.add_run("TESTABLE CONTROLS   •   TRACEABLE EVIDENCE   •   SYNTHETIC TEST DATA   •   ZERO FALSE ASSURANCE")
    set_run_font(r, BODY_FONT, 8.5, WHITE, True)
    set_col_widths(strip, [17.4])
    for _ in range(4):
        doc.add_paragraph().paragraph_format.space_after = Pt(0)
    # cover metadata table
    meta = [
        ("Prepared for", "ITI ERP programme — multi-institute ERP for Bihar private ITIs"),
        ("Document ID / version", "ITIERP-QA-E2E-001  |  v1.0"),
        ("Baseline date", "22 December 2026 (Asia/Kolkata)"),
        ("Status", "Issued for governance review — design baseline, NOT EXECUTED"),
        ("Classification", "Internal / Controlled QA"),
        ("Owner", "Senior QA Lead — ITI ERP"),
    ]
    mt = doc.add_table(rows=0, cols=2)
    for k, v in meta:
        cells = mt.add_row().cells
        cells[0].text = k.upper()
        cells[1].text = v
    set_col_widths(mt, [4.4, 13.0])
    for row in mt.rows:
        set_cell_margins(row.cells[0], top=50, bottom=50, start=0, end=80)
        set_cell_margins(row.cells[1], top=50, bottom=50, start=80, end=0)
        for idx, p in enumerate(row.cells[0].paragraphs):
            p.paragraph_format.space_after = Pt(0)
            for run in p.runs:
                set_run_font(run, BODY_FONT, 8, TEAL, True)
        for p in row.cells[1].paragraphs:
            p.paragraph_format.space_after = Pt(0)
            for run in p.runs:
                set_run_font(run, BODY_FONT, 8.8, INK)
    # thin top/bottom borders only via cell borders
    for row in mt.rows:
        for cell in row.cells:
            set_cell_borders(cell, bottom={"val": "single", "sz": 4, "color": LINE})
    return strip


def build_document_control(doc):
    add_heading(doc, "Document control", 2)
    body(doc, "This controlled QA baseline is issued for review and execution planning. It is deliberately explicit about what it is, what it is not, and what must still be decided before a pass/fail judgment is defensible.", size=10)
    info = [
        ("Document title", "ITI ERP — End-to-End QA Master Plan and Scenario Suite"),
        ("Document ID", "ITIERP-QA-E2E-001"),
        ("Version / status", "1.0  |  Issued for governance review — design baseline, not an execution record"),
        ("Baseline date", "22 December 2026, Asia/Kolkata"),
        ("Owner / author", "Senior QA Lead — Indian Education ERP assurance"),
        ("Required reviewers", "Compliance / Regulatory Owner; Product Owner; Engineering Lead; Security & Privacy Reviewer; DBA/DevOps Lead; Institute UAT Representative"),
        ("Companion artefacts", "Detailed test-case workbook v1.0 (212 cases); importable CSV; source and traceability registers"),
        ("Review trigger", "At every test-cycle kick-off, release candidate change, or material DGT/State/SIDH/curriculum rule change"),
    ]
    add_table(doc, ["Field", "Controlled value"], info, [4.0, 13.4], size=8.8, first_col_bold=True,
              first_col_color=TEAL_DARK)
    body(doc, "", space_after=2)
    add_heading(doc, "Revision history", 3)
    add_table(doc, ["Version", "Date (IST)", "Author", "Change summary"],
              [("1.0", "22-Dec-2026", "Senior QA Lead", "Initial controlled baseline: scope, regulatory traceability, 32 E2E scenarios, 33 controls, 212 detailed cases, templates and source register.")],
              [1.6, 2.5, 3.3, 10.0], size=8.6)
    body(doc, "", space_after=2)
    callout(doc, "Independent assurance notice — not a Government publication",
            ["This document is an independent professional QA artefact. It is not issued, approved, endorsed or certified by the Directorate General of Training (DGT), Ministry of Skill Development and Entrepreneurship (MSDE), NCVT, NCVET, Skill India Digital Hub (SIDH), BCECEB or any other Government authority. It does not itself certify legal or regulatory compliance and is not legal advice.",
             "Official schemes, circulars and portals change. Public sources were reviewed on 22 December 2026 and are indexed in Appendix A. The live source and the competent authority's current order take precedence; Compliance must sign the cycle rule cards before test execution."],
            fill=RED_LIGHT, accent=RED, title_color=RED, body_size=8.8)


def build_contents(doc):
    doc.add_page_break()
    add_heading(doc, "Contents", 2)
    items = [
        ("1", "Executive summary"),
        ("2", "Scope, system under test and boundaries"),
        ("3", "Regulatory basis, controls and open decisions"),
        ("4", "Risk-based test strategy"),
        ("5", "Environments, tools and synthetic test data"),
        ("6", "Entry, exit and suspension criteria"),
        ("7", "Roles, schedule, metrics and governance"),
        ("8", "End-to-end scenario suite (32 scenarios)"),
        ("9", "Detailed test cases and traceability"),
        ("10", "Defect, incident and regulatory escalation"),
        ("11", "UAT, release recommendation and sign-off"),
        ("12", "Assumptions and limitations"),
        ("A", "Appendix A — Source register, URLs and evidence notes"),
        ("B", "Appendix B — Execution pack and quick-start checklist"),
    ]
    table = doc.add_table(rows=0, cols=2)
    for num, title in items:
        cells = table.add_row().cells
        cells[0].text = num
        cells[1].text = title
    set_col_widths(table, [1.2, 15.8])
    for row in table.rows:
        set_cell_margins(row.cells[0], top=70, bottom=70, start=70, end=70)
        set_cell_margins(row.cells[1], top=70, bottom=70, start=90, end=90)
        for i, p in enumerate(row.cells[0].paragraphs):
            p.alignment = WD_ALIGN_PARAGRAPH.CENTER
            p.paragraph_format.space_after = Pt(0)
            for run in p.runs:
                set_run_font(run, TITLE_FONT, 11, TEAL, True)
        for p in row.cells[1].paragraphs:
            p.paragraph_format.space_after = Pt(0)
            for run in p.runs:
                set_run_font(run, BODY_FONT, 10.5, INK, True)
        for cell in row.cells:
            set_cell_borders(cell, bottom={"val": "single", "sz": 4, "color": LINE})
    body(doc, "", space_after=6)
    callout(doc, "Reading guide",
            ["Chapters 1–7 set the assurance frame and rules of engagement. Chapter 8 contains the narrative scenario suite; Chapter 9 explains the detailed workbook. Chapters 10–12 and the appendices cover defects, governance, assumptions and sources.",
             "The detailed execution field structure, decision tables, permission matrix, defect log and sign-off template are in the companion workbook: ITI_ERP_Detailed_Test_Cases_v1.0.xlsx."],
            fill=PALE_TEAL, accent=TEAL, title_color=TEAL_DARK, body_size=9.2)


def build_executive_summary(doc):
    doc.add_page_break()
    add_heading(doc, "1. Executive summary", 1)
    body(doc, "This pack defines how the ITI ERP release will be proven fit for use in a Bihar private-ITI environment operating under the Craftsmen Training Scheme. It connects every level of testing to a source-backed control: a DGT/MSDE or State rule where one exists, a documented institutional policy where the rule is an operational control, or a security/QA baseline where the requirement is about protecting people and public money. The suite is designed to expose the failures that matter most in an Indian education ERP: an ineligible admission, an unverified trainee treated as exam-ready, a wrong pass or certificate record, a fee ledger that does not balance, or a user seeing another institute's data.", size=10.2)
    add_kpi_cards(doc, [("212", "DETAILED TEST CASES"), ("32", "END-TO-END SCENARIOS"), ("33", "TESTABLE CONTROLS"),
                        ("115", "P0 CRITICAL CASES"), ("13", "OPEN DECISIONS — GATED"), ("13", "CASE DOMAINS COVERED")], cols=3)
    body(doc, "", space_after=2)
    add_heading(doc, "Assurance position", 2)
    positions = [
        ("Regulatory alignment is traceable, not self-certified.", "Thirty-three controls (RC-01 to RC-33) map to at least one scenario and one or more detailed cases. Every one of the 32 E2E scenarios is linked to cases. Official sources and internal policy sources are indexed separately; a product statement alone is never presented as a Government requirement."),
        ("The SIDH boundary is tested as a control.", "The approved ERP records observed DET/SIDH status; it does not log in to, upload to or export for SIDH. Tests prove that local approval stays PROVISIONAL, that only SIDH_VERIFIED with an official PRN activates an enrollment, and that no official identifier is generated by the ERP. The 22-vs-23 field and TraineeType mapping stays OPEN (OI-01/OI-10)."),
        ("Time-bound journeys require a controlled clock or a current open calendar.", "At the baseline date the CTS 2026 regular/BATCH_I admission window is closed following the notified final extension. Positive in-window admission cases are executable on an isolated clock-controlled environment frozen inside the officially notified window, or on a later notified session. QA must not change a shared or production clock to make a test pass."),
        ("Regulatory drift is a release risk, not a footnote.", "The live DGT register at review date carried circulars issued after the project's cited baseline, and DGT's public material includes a newer Electrician curriculum edition (CTS 3.0, Aug-2026) alongside the older edition cited in the repository. Compliance must lock current rule cards before execution. A stale master value is a blocker even if the software behaves exactly as coded."),
        ("Financial integrity is tested independently of the UI.", "Dedicated cases cover admission-date fee versioning, partial payments and allocation caps, waiver/adjustment/refund/reversal maths, idempotency, concurrency, immutable receipts, drawer cash and rollback. Evidence must include ledger/receipt/drawer reconciliation—not just a success toast."),
        ("Privacy, least privilege and auditability are pass/fail gates.", "Tests cover role ceilings, explicit per-membership grants, cross-institute isolation, CSRF/Origin, session controls, admin temporary-password gating and Aadhaar encryption/masked display/audited full access. Test evidence uses synthetic identifiers only and never real trainee data."),
    ]
    for i, (head, text) in enumerate(positions, 1):
        p = doc.add_paragraph()
        p.paragraph_format.space_after = Pt(6)
        p.paragraph_format.keep_together = True
        r1 = p.add_run(f"{i:02d}  {head}  ")
        set_run_font(r1, BODY_FONT, 9.8, TEAL_DARK, True)
        r2 = p.add_run(text)
        set_run_font(r2, BODY_FONT, 9.8, INK)
    add_heading(doc, "What is new in this baseline", 2)
    for t in [
        "A complete, priority-ranked case set of 212 cases with precondition/data, numbered steps, expected results, control references, scenario links, automation hint and blank evidence fields.",
        "A risk register and decision tables that convert dense DGT/State wording into executable boundary conditions while explicitly marking where a signed rule card is still required.",
        "A regulatory-drift watch that separates (a) current official sources, (b) project-approved owner decisions and (c) unresolved items. This avoids the common failure of writing 'COMPLIANT' over an unconfirmed mapping.",
        "A clear execution strategy for a closed admission window, synthetic official-reference doubles, synthetic Aadhaar test values and privacy-safe evidence.",
    ]:
        bullet(doc, t, size=9.8)
    add_heading(doc, "Bottom line for governance", 2)
    callout(doc, "Release position at issue",
            ["This is a design baseline, not a test result. All 212 cases are recorded as Not Run. No release recommendation can be made until execution against a recorded build and Compliance-signed rule cards is complete, with zero open S1/S2 defects, all P0 cases passed, and full evidence for the exit gates in Chapter 6."],
            fill=GOLD_LIGHT, accent=GOLD, title_color=AMBER, body_size=9.6)


def build_scope(doc):
    add_heading(doc, "2. Scope, system under test and boundaries", 1)
    add_heading(doc, "2.1 System under test", 2)
    body(doc, "The system under test is the multi-institute ITI ERP for Bihar private ITIs: a protected Vue 3/Vite workspace backed by a PHP/PDO API and MySQL/MariaDB. Its approved module sequence is Institute → Trade Unit → ITSU → Academic Intake → Batch → Admission → Enrollment → Fees → Exam → Certificate. Operationally, the ERP starts with institute and academic setup, then admission and local approval, fee account opening, DET/SIDH observation tracking, examinations, completion and NTC tracking; collection, waivers, refunds and reversals continue alongside and after certification.", size=10)
    add_table(doc, ["Assurance layer", "In scope for this suite"],
              [("Business workflow", "All approved institute, academic, admission, enrollment, DET/SIDH observation, fee, examination and NTC-tracking workflows, including negative and recovery paths."),
               ("Regulatory controls", "DGT/MSDE CTS scheme requirements, session/calendar and age/qualification rules reflected by DGT notices; NCVT/NCVET examination and certification context; SIDH/DET observation sequence; Bihar category/domicile context."),
               ("Platform & data", "Role/permission enforcement, tenant isolation, authentication/session security, CSRF/Origin, privacy controls, audit history, server-side validation, database transactional integrity."),
               ("Operations", "Fresh install, upgrade preflight/apply, backup/restore, outbox delivery, database outage/recovery, safe configuration and no production data in QA."),
               ("Quality attributes", "Usability/accessibility baseline for critical tasks, browser smoke, timezone rendering and performance/stability measurements against agreed thresholds.")],
              [3.7, 13.7], size=8.8, first_col_bold=True, first_col_color=TEAL_DARK)
    add_heading(doc, "2.2 Explicitly out of current scope", 2)
    body(doc, "The following boundaries are part of the approved product baseline. They matter because a false assumption here becomes a regulatory or reputational defect. QA verifies that these are not offered or implied, not that they are implemented.", size=9.8)
    for t in [
        "Performing official DET/SIDH submissions, logging in to Government portals, generating an upload/export file, or claiming an approved field mapping. The ERP records observed portal status only.",
        "Official NTC issuance by the ERP. DGT/NCVT certification is external; the ERP records the official tracking number, date and actors. It does not replace NCVT MIS/DGT certification.",
        "Seat-matrix generation or enforcement, instructor/IPRN eligibility and mapping, or the former source admission-list import. These are outside this private-ITI ERP scope; capacity comes from CTS unit strength.",
        "Admission document upload/storage and mobile OTP verification (approved as future features); the ERP keeps checklists and the printed form for paper documents.",
        "Automatic quota/category conversion or hard-coded non-domicile/UR rule for private direct admissions; trade-wise PwD eligibility; cross-institute Aadhaar hard block; APAAR as an admission gate.",
        "Legal advice or certification of compliance with Aadhaar/DPDP/other statutes. Privacy and security tests provide assurance evidence; legal applicability and notices remain for counsel/DPO.",
        "Statutory fee amounts, official fee policy or AITT examination fees paid on other portals. The fee suite tests the ERP's institutional fee controls, not Government fee policy.",
    ]:
        bullet(doc, t, size=9.4)
    add_heading(doc, "2.3 Approved operational chain and source of truth", 2)
    add_table(doc, ["Stage", "What the ERP records", "External or human authority"],
              [("1. Institute & affiliations", "Institute profile/MIS, trade units, affiliation status/order/history, ITSU and DST flag", "Trusted provisioner issues initial invitation; Principal records verified affiliation evidence. The ERP does not grant affiliation."),
               ("2. Calendar & batches", "Trusted-operator sessions/intakes/amendments; batch, course-year plan and training dates", "DGT/State notified calendar and order references. Institutes select/consume; they do not write shared calendars over HTTP."),
               ("3. Admission & review", "Nine-section application, eligibility evidence, Principal review decision, PROVISIONAL enrollment and occupied seat", "Institute staff verify original documents; Principal confirms equivalence/vocational checks where required."),
               ("4. Fee account", "Applicable fee structure by admission date, charges, ledger, payments, receipts, waivers/refunds/reversals and drawers", "Institution accounting policy and authorised staff; fee dues do not gate exams or NTC."),
               ("5. DET / SIDH observation", "SENT_BACK, DET_UPLOADED with SRN, SIDH_VERIFIED with PRN and append-only history", "Staff perform portal steps outside ERP; State/SIDH issue official IDs and perform verification."),
               ("6. Examination", "Declared AITT attempt/subject outcomes, attendance, principal relaxation and correction history", "DGT/NCVT/NIMI/State examination process; PRN holders alone sit the official exam."),
               ("7. Completion & NTC", "COMPLETED status after required years pass; NOT_ISSUED → ISSUED tracking record", "DGT/NCVT awards the official NTC; Principal records issue evidence, not the official issuance itself.")],
              [2.6, 7.0, 7.8], size=8.4, first_col_bold=True, first_col_color=TEAL_DARK)
    add_heading(doc, "2.4 Actors and role boundaries", 2)
    add_table(doc, ["Actor", "Primary authority in scope", "Boundary that tests must prove"],
              [("Trusted operator (CLI)", "Creates first-Principal invitation, shared masters, official sessions/intakes; maintenance utilities.", "No ordinary institute HTTP write path; no general delete; tools require verified data and explicit confirmation for destructive/large operations."),
               ("Principal", "Institute ownership, users/permissions, trade unit/ITSU, batch status, admission review, exam correction, NTC issue, fee approval/sensitive actions.", "Only where explicitly granted; can hold Principal-only permissions; remains accountable for delegation and documented reasons."),
               ("Administrator", "Delegated operational work: batch draft/manage, admission manage/portal if granted, fee collect/request, exam entry.", "At most one active per institute; cannot obtain Principal-only authority or act in another institute; must replace temporary password on first login."),
               ("Student", "Own profile/admission/fee/results/certificate/payment history reads only when each is explicitly granted.", "No staff writes, no other student's data; role alone grants nothing; revocation is immediate and pending activation is cancelled."),
               ("External authority / portal", "DGT/MSDE/NCVT/NCVET/SIDH/State issue rules, calendar, official identifiers, results and certificates.", "Outside the ERP trust boundary. QA does not operate these portals with synthetic or real data as part of this suite.")],
              [2.7, 8.0, 6.7], size=8.3, first_col_bold=True, first_col_color=TEAL_DARK)


def build_regulatory(doc):
    doc.add_page_break()
    add_heading(doc, "3. Regulatory basis, controls and open decisions", 1)
    add_heading(doc, "3.1 Source hierarchy used to decide expected results", 2)
    body(doc, "Where sources differ, QA does not choose the most convenient interpretation. The following hierarchy is applied and any conflict is raised for a signed Compliance decision before the affected case is executed.", size=9.8)
    for i, t in enumerate([
        "Current Central statute/order and applicable DGT/MSDE circulars, notifications, training calendars and official examination/supplementary guidelines, read in their latest effective version.",
        "Applicable State/UT rules and official State instructions (for Bihar fields, the BCECEB/ITICAT context; for DET/SIDH, the State's current process). State government-seat rules are not automatically extended to private direct admissions.",
        "The currently applicable DGT trade curriculum edition for trade-specific entry qualifications, age, duration, unit strength, subject set and pass regulation. If the edition changed, the applicable batch/intake transition must be formally documented.",
        "Documented product-owner decisions in the controlled project baseline (MASTER_BLUEPRINT, module blueprints/workflows, OPEN_DECISIONS) where no contrary official rule exists.",
        "Security, privacy-by-design, accessibility and QA good practice for matters that are product controls rather than notified education rules.",
    ], 1):
        numbered(doc, t, size=9.6)
    body(doc, "In this pack, control rows use 'Regulatory', 'State + Policy', 'Policy', 'Security / Privacy', 'Operational control' or 'QA baseline' to make the basis visible. A green test proves the implemented control matches the signed rule card; it does not by itself establish legal compliance.", size=9.2, italic=True, color=SLATE)

    add_heading(doc, "3.2 Official and ecosystem sources reviewed", 2)
    src_rows = []
    for s in content.SOURCES:
        src_rows.append((s["id"], f"{s['title']}\n{s['date']}", s["use"]))
    add_table(doc, ["ID", "Official / ecosystem source", "What it anchors in this pack"], src_rows, [1.15, 7.0, 9.25],
              size=7.6, header_size=8, first_col_bold=True, first_col_color=TEAL_DARK)
    body(doc, "Links, publishers and cautions are listed in Appendix A and the workbook's '09 Sources'. SRC-13 (Electrician CTS 3.0) is included specifically as drift evidence; it is not silently substituted for the older edition cited by the product baseline.", size=8.6, italic=True, color=SLATE)

    add_heading(doc, "3.3 Regulatory drift watch — action required before execution", 2)
    callout(doc, "Why this matters",
            ["A test suite can be perfectly executed against an obsolete rule and still give false assurance. The public DGT source register is live and contained material published after the repository's cited baseline. The items below are observations for Compliance to resolve; this QA pack does not claim that the newer instruments automatically change the ERP or that the ERP has failed to adopt them."],
            fill=AMBER_LIGHT, accent=GOLD, title_color=AMBER, body_size=9.2)
    for t in [
        "Review the live DGT Affiliation/Admission register (SRC-08) at kick-off. At 22-Dec-2026 it listed, among others, the 09-Oct-2026 final admission-extension order, a 13-Oct-2026 circular on one-time SIDH de-activation of discontinued migrated trainees, 01-Oct-2026 NIMS clarification, and 10-Nov-2026 affiliation/DST orders. Assess applicability to the release scope and record the disposition.",
        "Confirm the applicable Electrician curriculum edition. The project baseline cites CTS 2.0 (Jan-2024, SRC-14), while DGT-hosted files include Electrician CTS 3.0 NSQF-4 (Aug-2026, SRC-13). Entry wording, pass regulation, unit strength or subject set must not be taken from an edition that does not govern the batch being tested.",
        "Confirm the current session's notified cut-off, age checklist, code and upload instructions. The 2026 final closing date was extended by official order; extension scope must be applied to the correct pattern(s) and preserved in intake history, not hard-coded into a trainee record.",
        "Confirm the age-threshold wording and its decision point. Some DGT institute admission notices state a minimum age of 14 years as on the first day of the academic session, while the project's transcription of the SIDH Annexure-II checklist says 'greater than 14 years' as on the session checklist date. Compliance must document which test applies to trade entry (session start date) and which applies to the SIDH upload gate; QA must not collapse them into one assumption.",
        "Obtain written DGT/State clarification for SIDH field mapping/TraineeType before any export/upload is considered (OI-01/OI-10). No developer inference is an acceptable oracle.",
        "Re-check the current supplementary examination order before testing the three-attempt limit (SRC-06). Annual examination instructions may be revised.",
    ]:
        bullet(doc, t, size=9.3)
    body(doc, "Disposition: Compliance/Regulatory Owner records 'no impact', 'rule card updated', or 'release blocker' for each item, with source date/version, before Cycle 1 starts. Any rule change reopens impact analysis for linked control IDs and test cases.", size=9.0, italic=True, color=SLATE)

    add_heading(doc, "3.4 Control catalogue (RC-01 to RC-33)", 2)
    body(doc, "Each control is an assurance statement that can be proven or disproven by linked cases. Full case mappings are in the workbook's '04 Regulatory Traceability' sheet; summary counts are in Chapter 9.", size=9.2)
    ctrl_rows = [(rc, domain, stmt, "") for rc, domain, stmt, klass, srcs in content.CONTROLS]
    # Replace fourth column with compact basis text.
    ctrl_rows = [(rc, domain, stmt, klass) for rc, domain, stmt, klass, srcs in content.CONTROLS]
    add_table(doc, ["RC", "Domain", "Testable control statement", "Basis"], ctrl_rows,
              [1.15, 2.8, 11.0, 2.45], size=7.6, header_size=8, first_col_bold=True, first_col_color=TEAL_DARK)

    add_heading(doc, "3.5 Open decisions — what QA must not pretend to know", 2)
    body(doc, "An OPEN item is not approved for implementation merely because it is listed. The tests below verify guardrails and prevent unsafe guesses; they do not create law, invent an official identifier, or turn an unresolved mapping into a pass criterion. Closure requires a documented decision and controlled baseline update.", size=9.2)
    open_rows = [(oid, topic, state, treatment) for oid, topic, state, treatment, rc, scen in content.OPEN_ITEMS]
    add_table(doc, ["ID", "Open topic", "Current gap / state", "QA treatment until decided"], open_rows,
              [1.2, 3.0, 6.3, 6.9], size=7.5, header_size=8, first_col_bold=True, first_col_color=AMBER)


def build_strategy(doc):
    doc.add_page_break()
    add_heading(doc, "4. Risk-based test strategy", 1)
    body(doc, "The strategy concentrates effort where a defect can deny a trainee's legitimate opportunity, create an unlawful or misleading official record, expose personal data, or misstate money. Coverage is layered so that an E2E pass is never accepted without underlying database, API, permission and negative-path evidence.", size=10)
    add_heading(doc, "4.1 Test levels and types", 2)
    add_table(doc, ["Level / type", "Primary purpose", "How it appears in this pack"],
              [("Regulatory acceptance", "Prove each rule outcome at legal/regulatory boundaries using signed rule cards.", "P0 boundary, negative and E2E cases; control catalogue; decision tables."),
               ("End-to-end business journeys", "Prove the integrated institute workflow and cross-module state invariants from setup to NTC/day-end.", "32 E2E scenarios and narrative cards; linked case evidence."),
               ("Functional / API", "Verify each endpoint, validation, state transition and response contract.", "212 case set cover; direct API requests with valid/invalid payloads."),
               ("Data integrity & concurrency", "Prove atomicity, uniqueness, locks, idempotency, balances and history preservation.", "Dedicated DI cases, race fixtures, forced rollback; SQL/ledger reconciliation."),
               ("Security & privacy", "Prove least privilege, tenant boundary, session/CSRF, input/output security and high-sensitivity data controls.", "SEC, AUTH, FEE, RPT and privacy cases; permission matrix; log/DB review."),
               ("Integration observation", "Verify portal observations, transitions and trusted sync/shell boundaries without touching official portals.", "SIDH cases with synthetic observation fixtures; same-gate tests."),
               ("Upgrade & migration", "Prove data preservation, preflight, confirmation, rerun safety and production-migration gating.", "OPS/E2E-28; simulated prior-release DB copy."),
               ("Recovery & operations", "Prove backup restore, outbox worker, database outage and safe errors.", "OPS cases; E2E-29; DBA runbook evidence."),
               ("UAT", "Business/Compliance users confirm journey fitness and residual risk within approved scope.", "Role-based walkthroughs and sign-off; does not replace QA evidence."),
               ("Regression", "Re-run risk-linked cases after defect fixes, rule-card changes or release-candidate updates.", "Traceability re-opened by control ID; smoke plus impacted full cases.")],
              [3.3, 6.3, 7.8], size=8.1, first_col_bold=True, first_col_color=TEAL_DARK)
    add_heading(doc, "4.2 Risk register", 2)
    risk_rows = [(rid, topic, exposure, response) for rid, topic, desc, exposure, response in content.RISKS]
    add_table(doc, ["ID", "Risk", "Exposure (likelihood / impact)", "Required response"], risk_rows,
              [1.15, 3.3, 2.75, 10.2], size=7.7, header_size=8, first_col_bold=True, first_col_color=TEAL_DARK)
    add_heading(doc, "4.3 Priority and test-depth rules", 2)
    add_table(doc, ["Priority", "Definition used in the workbook", "Execution expectation"],
              [("P0 — Critical", "Direct regulatory eligibility/record risk, identity/tenant breach, official-ID fabrication, certification ineligibility, money loss/imbalance, or a control on which the workflow's integrity depends. 115 cases.", "Execute in smoke and every release cycle. Blocking: pass required (or formally approved N/A outside scope) before exit."),
               ("P1 — High", "Material business-control, security, data-quality, upgrade or recovery defect with a reasonable workaround or narrower exposure. 82 cases.", "Execute in full-cycle testing and impacted regression; must be passed or risk-accepted by the accountable owner before exit."),
               ("P2 — Medium", "Low direct control impact: limited UX/configuration/reporting flaw, cosmetic or lower-probability edge within an otherwise protected path. 15 cases.", "Execute in full cycle where feasible; may be deferred with owner/risk acceptance.")],
              [2.2, 8.7, 6.5], size=8.1, first_col_bold=True, first_col_color=TEAL_DARK)
    body(doc, "Priority is assigned to the case, not to a defect's eventual severity. A failure in a P0 case is usually an S1/S2 defect but severity is confirmed by impact. Automation candidates are marked Yes, Partial or No in the workbook; automation does not change the priority or waive manual/exploratory evidence.", size=8.9, italic=True, color=SLATE)
    add_heading(doc, "4.4 Dynamic oracles, clock control and exploratory testing", 2)
    for t in [
        "Rule cards are the executable oracle. For each cycle, Compliance signs a compact card per active trade/session with source URL/date, qualification/subject/min-age/max-age, unit strength, pass marks/subjects, session code/cut-off and active admission window. Tests record the card version they used.",
        "Never hard-code a closing date, age cutoff or curriculum edition in automation without a rule-card link. The value must be data-driven and updated from an official order. Tests assert both the in-force value and the correct scope (for example an extension only to notified patterns).",
        "Use an isolated, approved clock-controlled environment for time-bound journeys where today's date is outside the notified window. Also execute actual-clock closure checks. Do not mutate system time, production data or the shared staging environment.",
        "Exploratory charters (time-boxed 60–90 minutes) supplement scripted cases: start with 'follow the status of one trainee across every screen, including after each error'; look for missing child records, stale UI states, leaked identifiers, mismatched totals and broken back/refresh/retry behaviour. File findings under the linked control/case.",
        "Idempotency, concurrency and rollback require instrumentation at the DB/transaction layer. A user-facing 'saved' message is never sufficient evidence of atomicity or allocation correctness.",
    ]:
        bullet(doc, t, size=9.3)


def build_environments(doc):
    doc.add_page_break()
    add_heading(doc, "5. Environments, tools and synthetic test data", 1)
    add_heading(doc, "5.1 Environment requirements", 2)
    add_table(doc, ["Environment / component", "Purpose and minimum controls"],
              [("Isolated QA application + database", "Dedicated database per run, fresh-install or approved upgrade baseline, no production connectivity; backend PHP app, MySQL/MariaDB, test SMTP/mail sink; logs accessible only to test team."),
               ("Controlled-clock clone", "Clone of QA with approved time-travel for in-window admission/age/expiry tests. Must never connect to production or external portal/SMTP. Record virtual business date in every evidence item."),
               ("Automation/browser matrix", "Playwright/browser + API client; latest two stable versions of agreed browsers. Collect console/network logs; network throttling and viewport/zoom controls for UX/NFR."),
               ("Mail / outbox sink", "Synthetic mailbox that captures invitations/resets/activation. Confirm unique intended recipients, tokens single-use and no real emails leave the test system."),
               ("DB/fault instrumentation", "Read-only SQL for reconciliation; isolated fault hooks or controlled DB/service stop for rollback/outage tests. No hooks enabled in production."),
               ("Evidence repository", "Access-controlled store for sanitized screenshots, request/response excerpts, SQL result extracts, PDFs/prints and reconciliation workbooks; evidence IDs recorded against cases."),
               ("Secret store", "Test credentials only in approved secret manager; rotate them after cycle or when exposed. Never embed credentials/tokens in scripts, tickets, screenshots or this pack.")],
              [4.4, 13.0], size=8.2, first_col_bold=True, first_col_color=TEAL_DARK)
    add_heading(doc, "5.2 Synthetic test-data packs", 2)
    pack_rows = [(pid, name, desc) for pid, name, desc, used in content.DATA_PACKS]
    add_table(doc, ["Pack", "Name", "Controlled content and purpose"], pack_rows,
              [1.25, 3.7, 12.45], size=7.8, first_col_bold=True, first_col_color=TEAL_DARK)
    add_heading(doc, "5.3 Handling high-sensitivity identifiers", 2)
    callout(doc, "Non-negotiable data rules",
            ["Synthetic only: no real trainee's Aadhaar, APAAR, mobile, email, photograph, certificate, fee or identity record. Use reserved test domains and clearly synthetic portal observations in an isolated environment. A synthetic SRN/PRN is never a real identifier and never leaves QA.",
             "Aadhaar tests use an approved sandbox test value where available; otherwise a flagged synthetic Verhoeff-valid test value. Never derive or copy a number from a real person. Full Aadhaar appears only in the isolated test database and controlled retrieval test, never in screenshots/defect text.",
             "Official portals are not operated by QA for this suite. If a future approved integration test with official systems is required, it needs a separate protocol, written authorisation and real-data handling assessment."],
            fill=PALE_TEAL, accent=TEAL, title_color=TEAL_DARK, body_size=9.0)
    add_heading(doc, "5.4 Evidence standard", 2)
    add_table(doc, ["Evidence element", "Minimum requirement"],
              [("Build & environment", "Release/build version, source commit, environment/base URL, DB snapshot/seed/rule-card version, virtual business date if clock-controlled."),
               ("Case result", "Status from the controlled vocabulary; actual result in concrete terms (not 'works'); tester and timestamp (IST); test-case ID and priority."),
               ("Functional proof", "Request/response excerpt or screenshot(s) showing actor, object, state before/after and relevant labels. Avoid full-page images when a precise field-level capture is available."),
               ("Data proof", "Where state/ledger/atomicity matters: read-only SQL extracts or reconciliation view showing rows/counts/amounts/timestamps/history. Redact PII/secrets."),
               ("Defect linkage", "Failed case(s), defect ID, severity/priority, owner/status; retest evidence against the fixed build; regression scope identified."),
               ("Governance conclusion", "An approved sign-off summary stating pass/fail counts, open defects/residual risks, rule-card version, any conditional approvals and named accountable signatories.")],
              [3.7, 13.7], size=8.0, first_col_bold=True, first_col_color=TEAL_DARK)


def build_criteria(doc):
    doc.add_page_break()
    add_heading(doc, "6. Entry, exit and suspension criteria", 1)
    add_heading(doc, "6.1 Entry criteria — all must be true for the scoped cycle", 2)
    for i, t in enumerate([
        "Approved scope and release-candidate build are recorded (commit SHA/artifact), and the QA plan/rule cards are signed by the relevant owners.",
        "Compliance has reviewed the DGT/State/curriculum source register, resolved or dispositioned drift items, and signed every rule card that affects a dynamic expected value.",
        "Isolated QA environment and synthetic data packs are ready; no production PII or credentials are present; test SMTP/portal boundary is configured.",
        "Defect workflow, evidence repository, release gate owners and test tooling are available; backup/restore points exist for the test database.",
        "Known open decisions are recorded with QA treatment; tests that depend on an unresolved rule are marked Blocked rather than guessed.",
    ], 1):
        numbered(doc, t, size=9.4)
    add_heading(doc, "6.2 Exit criteria — release recommendation requires evidence", 2)
    exit_items = [
        "100% of P0 cases executed on the recorded candidate; every executed P0 case Pass (or formally approved N/A where genuinely outside build scope).",
        "100% of P1 cases executed or individually risk-accepted by the Product Owner with QA/Compliance visibility; no unexplained gaps in controls RC-01 to RC-33.",
        "Zero open S1 or S2 defects; no unretested fix for an S1/S2; all retests and impacted regression completed. Any S3/S4 accepted has owner, rationale and target.",
        "All 33 controls have linked, executed evidence or an approved owned exception; all 32 E2E scenarios have their linked evidence complete.",
        "No unexplained balance in fee ledger/payments/receipts/drawer; no unauthorised cross-tenant/data access; no full-Aadhaar/secret leakage; no fabricated official ID/certificate.",
        "The actual execution date/window and current rule cards are valid; if a regulatory change occurred mid-cycle, impact analysis and affected retesting are complete.",
        "Upgrade/preflight/backup/restore/outbox readiness checks passed for the candidate; residual risks, conditions and decisions are documented.",
        "UAT and formal sign-off recorded by named accountable roles in the workbook '11 Sign-off' sheet or equivalent controlled record.",
    ]
    for i, t in enumerate(exit_items, 1):
        numbered(doc, t, size=9.4)
    add_heading(doc, "6.3 Suspension and resumption criteria", 2)
    for t in [
        "Suspend the affected test area immediately on suspected cross-tenant PII/full-Aadhaar exposure, authentication/privilege bypass, fabricated official identifier/certificate, ledger corruption, or any condition that could cause real-world harm. Preserve evidence, notify the incident/security owner and do not continue using a compromised credential/environment.",
        "Suspend the cycle when the environment/data is not trustworthy (wrong schema not remediated, production data used, clock-control unapproved, test SMTP sending real mail) or when an official rule change invalidates the oracle for P0 controls.",
        "Resume only after root cause/containment is understood, the environment is reset/restored from a known snapshot, affected credentials rotated, and the QA Lead confirms the scope/rule card remains valid. Document incident-to-retest traceability.",
    ]:
        bullet(doc, t, size=9.3)
    add_heading(doc, "6.4 Test summary report — minimum fields", 2)
    add_table(doc, ["Section", "Content required"],
              [("Identity", "Candidate/build/commit, environment, snapshot/seed, rule-card register version, planned vs actual dates, cycle lead."),
               ("Results", "Counts by module, priority and status; pass rate; planned vs executed; automation vs manual; deviation from scope; coverage by control."),
               ("Defects", "Open/closed counts by severity; unresolved defects with impact, workaround, owner/date; S1/S2 retest evidence; accepted risks."),
               ("Data & compliance", "Reconciliation result summary; privacy/security exceptions; regulatory drift dispositions; open decisions and blocked controls."),
               ("Recommendation", "Go / Conditional Go / No-Go with reasons, conditions, owners/dates, named QA/Compliance/Product/Engineering/UAT sign-off.")],
              [3.4, 14.0], size=8.3, first_col_bold=True, first_col_color=TEAL_DARK)


def build_governance(doc):
    doc.add_page_break()
    add_heading(doc, "7. Roles, schedule, metrics and governance", 1)
    add_heading(doc, "7.1 Roles and RACI", 2)
    add_table(doc, ["Role", "Accountability in this QA baseline"],
              [("QA Lead (author/owner)", "Owns plan, suite integrity, traceability and quality of evidence; triages defects with Product/Compliance; owns exit recommendation. A/R for test design, execution governance and summary reporting."),
               ("QA Engineers / automation", "Prepare data/environment within rules, execute assigned cases, attach evidence, raise defects, retest and maintain automation. R for execution and evidence."),
               ("Compliance / Regulatory Owner", "Interprets current official rules; signs rule cards; resolves drift and open decisions; co-approves regulatory exceptions. A for regulatory interpretation; C on test results."),
               ("Product Owner / Business Analyst", "Confirms approved product policy/scope and acceptance priorities; decides risk acceptance for product gaps; owns open-decision disposition. A for scope/priority trade-offs."),
               ("Engineering Lead / developers", "Provides fixed build, defect fixes, transaction instrumentation and technical analysis; does not close QA defects without retest evidence. R for fixes; C/A for technical design."),
               ("DBA / DevOps", "Provides isolated environments, backup/restore, upgrade rehearsal, logs, job/worker execution and safe configuration. R for operational test enablement."),
               ("Security / Privacy Reviewer", "Threat-reviews access, PII, Aadhaar/APAAR, logging and incident controls; validates S1 security/privacy findings and residual risk. C/A for security acceptance."),
               ("UAT Representatives (Principal/Admin/finance/exam roles)", "Validate real-world usability and workflow fitness within approved scope; record acceptance/rejection; do not replace QA evidence."),
               ("External portal/authority", "Not a project role. Source of rules and official actions only; no QA access or submission.")],
              [4.3, 13.1], size=8.1, first_col_bold=True, first_col_color=TEAL_DARK)
    body(doc, "R = responsible for doing the work; A = accountable for the outcome/decision; C = consulted; I = informed. Where one person holds multiple small-team roles, Separation of Duties still applies to financial approvals and the QA evidence review of their own code/work.", size=8.7, italic=True, color=SLATE)
    add_heading(doc, "7.2 Indicative execution schedule", 2)
    add_table(doc, ["Phase", "Working days", "Focus", "Phase exit evidence"],
              [("P0 — Baseline lock", "2", "Kick-off; source/curriculum drift review; sign rule cards; build/scope freeze; open-decision triage.", "Signed rule cards, baseline register, agreed scope/data plan."),
               ("P1 — Readiness", "2", "Provision isolated environments/synthetic data; validate fixtures; tooling smoke; walkthrough of high-risk flows.", "Environment/data readiness checklist; automation smoke; test-readiness sign-off."),
               ("P2 — Smoke & access", "2", "Authentication/roles/tenant boundaries; health; core happy path smoking; stop-the-line issues.", "Smoke result pack; RBAC matrix; Go/No-Go to deep cycle."),
               ("P3 — Functional/E2E Cycle 1", "8", "Execute all P0/P1 by module; scenario journeys; record defects; independent DB reconciliation.", "Cycle 1 summary; defect log triaged; coverage report; data integrity checks."),
               ("P4 — Depth cycle", "4", "Negative/boundary; concurrency/idempotency/rollback; privacy/security; NFR/browser/accessibility.", "Depth evidence pack; security/privacy checklist; performance baseline."),
               ("P5 — Fix/retest & regression", "4", "Fix verification, impacted regression, full P0 rerun; retest S1/S2; update traceability.", "Fix verification log; clean P0 run; residual defect list."),
               ("P6 — UAT & operational rehearsal", "3", "Role-based UAT; upgrade/restore/outbox rehearsal; final rule-card confirmation; sign-off.", "UAT acceptance, operational evidence, final test summary and recommendation."),
               ("Total (planning estimate)", "25 ≈ 5 weeks", "Excludes external portal waiting time/regulatory decision delays; small-team parallel execution may reduce elapsed time.", "This is an estimate, not a commitment; actual dates are recorded in '12 Execution Cycles'.")],
              [3.2, 1.45, 7.65, 5.1], size=7.6, first_col_bold=True, first_col_color=TEAL_DARK)
    add_heading(doc, "7.3 Metrics and reporting cadence", 2)
    add_table(doc, ["Metric", "Definition / formula", "Purpose and gate"],
              [("Case-execution progress", "Cases with status other than Not Run ÷ 212.", "Track coverage of planned work; not a quality pass indicator."),
               ("Priority execution", "Executed P0 ÷ 115; executed P1 ÷ 82.", "Confirms risk-based progress; P0 must reach 100%."),
               ("Pass rate", "Pass ÷ (Pass+Fail+In Progress? use attempted = Pass+Fail).", "Reported with scope/denominator; never hides blocked/Not Run."),
               ("Control coverage", "Controls with at least one executed linked case ÷ 33; and fully passed controls ÷ 33.", "Confirms end-to-end assurance, not just case count."),
               ("Defect discovery/escape", "Defects by severity/module/phase; escaped-to-later-phase count.", "Trend quality; review P0/P1 clusters and test gaps."),
               ("S1/S2 ageing", "Open S1/S2 count and age from discovery.", "Zero open at exit; daily escalation while open."),
               ("Financial reconciliation variance", "Count/amount of unexplained ledger/receipt/drawer differences.", "Must be zero for release; report exact rupee/paise variance."),
               ("Requirement volatility", "Rule cards/open decisions changed after kick-off; impacted cases.", "Re-open affected tests; confirm rule version before sign-off.")],
              [3.3, 6.1, 8.0], size=7.9, first_col_bold=True, first_col_color=TEAL_DARK)
    for t in [
        "Daily QA stand-up (15 min): progress by P0, blockers, new defects/regulatory changes. Weekly quality review: QA Lead, Product, Engineering, Compliance; review risk/defect trend and open decisions.",
        "Immediate escalation: any suspected S1/S2, data/privacy incident, fabricated official identifier, or rule conflict. Do not wait for the weekly forum.",
        "At cycle end: QA Lead issues the test summary against entry/exit criteria; Compliance certifies rule-card validity; Product decides risk acceptance; Engineering confirms build/fix state; UAT records acceptance. The sign-off sheet is completed only after evidence exists.",
    ]:
        bullet(doc, t, size=9.1)


def build_scenarios(doc):
    new_section(doc, landscape=True)
    add_heading(doc, "8. End-to-end scenario suite", 1)
    body(doc, "The 32 scenarios below are the business-facing backbone of the test design. Each is written as a testable journey with a clear starting state, critical outcomes and exit evidence. A scenario passes only when every linked P0 case (and applicable P1) has passed evidence; a single positive screen is not sufficient. IDs E2E-01 to E2E-32 are referenced throughout the workbook.", size=9.2)
    headers = ["ID", "Phase", "Scenario & objective", "Primary actors", "Critical expected outcomes / exit evidence", "Controls", "Pri."]
    rows = []
    for sid, phase, title, actors, obj, pre, critical, exit_state, rc, prio in content.E2E:
        rows.append((sid, phase, f"{title}\n{obj}", actors, f"{critical}\nExit: {exit_state}", rc.replace(",", ", "), prio))
    add_table(doc, headers, rows, [1.15, 1.55, 7.0, 3.5, 9.3, 2.0, 0.85], size=7.1, header_size=7.5,
              first_col_bold=True, first_col_color=TEAL_DARK, align_center_cols=[6])
    # colour only the priority text in the last column
    tbl = doc.tables[-1]
    for i, row in enumerate(content.E2E, 1):
        prio = row[9]
        for run in tbl.rows[i].cells[6].paragraphs[0].runs:
            run.font.color.rgb = C(RED if prio == "P0" else AMBER if prio == "P1" else SLATE)
            run.bold = True
    body(doc, "Reading the table: 'controls' are the assurance statements proven by the scenario; the detailed case IDs and full rule mappings are in the workbook. Every control and every scenario has at least one linked detailed test case (validated at build time).", size=8.0, italic=True, color=SLATE)

    new_section(doc, landscape=False)
    add_heading(doc, "8.1 Scenario narratives and test focus", 2)
    body(doc, "Each card expands the journey into its decisive control points. Use these narratives for test-data setup, exploratory charters and UAT walkthroughs; use the workbook for step-by-step execution and expected results.", size=9.2)
    for idx, (sid, phase, title, actors, obj, pre, critical, exit_state, rc, prio) in enumerate(content.E2E, 1):
        p = doc.add_paragraph()
        p.paragraph_format.space_before = Pt(7)
        p.paragraph_format.space_after = Pt(1)
        p.paragraph_format.keep_with_next = True
        r = p.add_run(f"{sid}  {title}")
        set_run_font(r, TITLE_FONT, 10.8, TEAL_DARK, True)
        rr = p.add_run(f"   {prio} · {phase}")
        set_run_font(rr, BODY_FONT, 7.5, GOLD if prio == "P0" else SLATE, True)
        label_value(doc, "Actors / controls", f"{actors}   |   {rc.replace(',', ', ')}", label_color=SLATE, size=8.1, space_after=2)
        q = doc.add_paragraph()
        q.paragraph_format.space_after = Pt(3)
        q.paragraph_format.line_spacing = 1.04
        q.paragraph_format.left_indent = Cm(0.15)
        q.paragraph_format.keep_together = True
        txt = content.SCENARIO_NARRATIVES[sid]
        num = q.add_run("Focus  ")
        set_run_font(num, BODY_FONT, 8.2, GOLD, True)
        run = q.add_run(txt)
        set_run_font(run, BODY_FONT, 9.15, INK)
        # linked cases summary
        linked = [c["id"] for c in CASES if sid in c["e2e"]]
        p2 = doc.add_paragraph()
        p2.paragraph_format.space_after = Pt(2)
        p2.paragraph_format.line_spacing = 1.0
        r1 = p2.add_run("Linked cases  ")
        set_run_font(r1, BODY_FONT, 7.6, SLATE, True)
        r2 = p2.add_run(", ".join(linked))
        set_run_font(r2, BODY_FONT, 7.6, SLATE)


def build_detailed(doc):
    doc.add_page_break()
    add_heading(doc, "9. Detailed test cases and traceability", 1)
    body(doc, "The companion workbook is the execution instrument. It contains 212 detailed cases, all initially Not Run. Every case has a unique ID, module, objective, type, priority, actor, controlled preconditions/data, numbered steps, expected result, control references, E2E links, automation guidance and blank evidence/run fields. The import CSV mirrors the execution columns for a test-management tool.", size=9.7)
    add_heading(doc, "9.1 Detailed case design conventions", 2)
    add_table(doc, ["Field / convention", "Meaning and minimum quality bar"],
              [("Case ID / module", "Domain prefix + zero-padded number (e.g. ADM-020). Module appears in dashboard and filters. IDs are stable for defect linkage."),
               ("Objective", "The single assurance question the case answers. Avoid restating only the steps."),
               ("Type / priority", "Primary technique (E2E, Boundary, Negative, Security, Data Integrity, etc.) and P0/P1/P2 per section 4.3."),
               ("Role / actor", "Explicit membership/role/grant required for the scenario. 'Principal-only' is never assumed from UI visibility."),
               ("Preconditions & data", "State, fixture, controlled date/time, test-data pack, server/permission/DB setup. Dynamic official values must reference the signed rule card."),
               ("Steps", "Numbered, reproducible actions at UI/API/DB level as appropriate; includes negative/boundary setup and evidence capture."),
               ("Expected result", "Observable/assertable outcome with exact domain error/state/equation where known; includes no-side-effect invariants for failures."),
               ("RC / E2E links", "Regulatory control(s) and core journey(s) this case evidences. Full traceability is generated from these links."),
               ("Automation", "Yes / Partial / No as a candidate for automation. Partial means API/DB verification with manual UI/UX or setup evidence."),
               ("Execution fields", "Execution Status, Actual Result / Evidence Ref, Defect ID, Executed By, Executed On, Notes/Blockers. Use controlled vocabulary; record IST date/time.")],
              [3.5, 13.9], size=8.0, first_col_bold=True, first_col_color=TEAL_DARK)
    add_heading(doc, "9.2 Case distribution by module", 2)
    modules = list(dict.fromkeys(c["module"] for c in CASES))
    rows = []
    for m in modules:
        cs_ = [c for c in CASES if c["module"] == m]
        pc = Counter(c["priority"] for c in cs_)
        rc_set = sorted({r for c in cs_ for r in c["rc"]})
        rows.append((m, str(len(cs_)), str(pc["P0"]), str(pc["P1"]), str(pc["P2"]), f"{rc_set[0]}–{rc_set[-1]}" if len(rc_set) > 1 else rc_set[0]))
    rows.append(("TOTAL", str(len(CASES)), "115", "82", "15", "RC-01–RC-33"))
    add_table(doc, ["Module / domain", "Cases", "P0", "P1", "P2", "Linked controls"], rows,
              [6.3, 1.6, 1.2, 1.2, 1.2, 5.9], size=8.2, first_col_bold=True, first_col_color=TEAL_DARK, align_center_cols=[1, 2, 3, 4])
    add_heading(doc, "9.3 Traceability and coverage statement", 2)
    for t in [
        "All 33 controls (RC-01 to RC-33) are linked to at least one case and at least one E2E scenario; all 32 scenarios (E2E-01 to E2E-32) are linked to at least one case. Build-time validation rejects an unmapped control/scenario or duplicate case ID.",
        "The workbook '04 Regulatory Traceability' lists every control's source refs, scenario links and the complete case ID set, with counts. A 'Designed — not executed' label is used deliberately: coverage is not a claim of passing or of execution.",
        "Automation candidates: Yes/Partial/No are included per case. Automation likely covers API validation, permission matrices, state-machine/negative cases, ledger arithmetic and concurrency harnesses; manual/partial evidence is expected for document print, accessibility, exploratory/UAT and some data-proof steps.",
        "Defects must link back to failed case ID(s) and control ID(s). When a rule card changes, the QA Lead queries linked cases/controls, reclassifies impact and adds the changed rule-card version to affected evidence.",
    ]:
        bullet(doc, t, size=9.1)


def build_defects(doc):
    doc.add_page_break()
    add_heading(doc, "10. Defect, incident and regulatory escalation", 1)
    add_heading(doc, "10.1 Severity model", 2)
    add_table(doc, ["Severity", "Definition and examples", "Release treatment"],
              [(sev, desc, treatment) for sev, name, desc, treatment in content.DEFECT_SEVERITIES],
              [1.8, 11.3, 4.3], size=8.0, first_col_bold=True, first_col_color=RED)
    body(doc, content.DEFECT_PRIORITY_NOTES, size=8.9, italic=True, color=SLATE)
    add_heading(doc, "10.2 Triage and closure flow", 2)
    steps = [
        ("Identify & contain", "Record the observable failure and evidence reference. For suspected S1/S2, stop using the affected flow/credential/environment and notify the QA Lead + Security/Compliance/Engineering duty owner immediately."),
        ("Log in Defect Log", "Enter severity, priority, linked case/control, environment/build, reproduction steps, expected vs actual, regulatory/financial/privacy impact and owner. Redact sensitive values."),
        ("Triage", "QA Lead + Product + Engineering + Compliance as needed confirm severity/priority, scope, duplicate/related issues and workaround. Do not downgrade severity solely to avoid a release block."),
        ("Fix & evidence", "Engineering records root cause/fix commit/build. Database/data corrections require a separately reviewed script or controlled test reset; never hand-edit production/test evidence."),
        ("Retest & regress", "QA repeats failed case on the fixed build, plus linked/negatively affected cases, transaction/ledger checks and reporting. S1/S2 closure needs QA Lead evidence review; security/privacy needs appropriate reviewer."),
        ("Close or accept", "Closure records fixed build, retest evidence and approver. Residual S3/S4 may be accepted by Product Owner with QA/Compliance visibility and owner/target. Regulatory or privacy exceptions are not 'accepted' by QA alone."),
    ]
    for i, (head, text) in enumerate(steps, 1):
        p = doc.add_paragraph()
        p.paragraph_format.space_after = Pt(3)
        r1 = p.add_run(f"{i}. {head} — ")
        set_run_font(r1, BODY_FONT, 9.3, TEAL_DARK, True)
        r2 = p.add_run(text)
        set_run_font(r2, BODY_FONT, 9.3, INK)
    add_heading(doc, "10.3 Regulatory and privacy incident triggers", 2)
    for t in [
        "Any real or likely exposure of Aadhaar/APAAR or another trainee's personal data beyond authorised access, including cross-tenant access, full Aadhaar in a list/log/print, or a leaked test credential containing real access.",
        "Any official-looking identifier, certificate, QR/digital signature, exam result or portal-verified claim generated or implied without the corresponding official evidence.",
        "Admission or exam/certificate eligibility decision that contradicts the signed current rule card, including over-capacity, stale curriculum cut-off/entry rule, wrong pass mark, attendance/supplementary error, or a fee-based hidden gate.",
        "Evidence that a live DGT/State notification changes a rule used in testing. Pause affected tests, notify Compliance/Product and record the source; do not backdate/force a pass.",
    ]:
        bullet(doc, t, size=9.1)
    callout(doc, "Escalation principle",
            ["When uncertain whether an issue is a defect, environment problem, open decision or regulatory change: preserve evidence, mark the case Blocked, name an owner and escalate. Silence or a guessed rule is not a resolution."],
            fill=AMBER_LIGHT, accent=GOLD, title_color=AMBER, body_size=9.2)


def build_signoff_uat(doc):
    doc.add_page_break()
    add_heading(doc, "11. UAT, release recommendation and sign-off", 1)
    body(doc, "UAT confirms that representative institute users can perform the approved workflows and accept residual business risk. It does not replace technical/regulatory QA, and a UAT 'looks good' cannot override an open S1/S2 or a missing P0 pass.", size=9.8)
    add_heading(doc, "11.1 UAT scope for the baseline", 2)
    add_table(doc, ["UAT group", "Representative journey(s)", "Expected participant(s)"],
              [("Institute leadership & governance", "Bootstrap/handover, roles and permissions, affiliation/ITSU setup, batch approval, admission review, NTC issue sign-off.", "Prospective/current Principal, institute administrator/trustee representative."),
               ("Admission office", "Application capture, correction/resubmission, duplicate/re-admission handling, printing checklist/form, portal-status observation recording, withdrawal/cancellation.", "Admission clerk/operator; Principal reviewer."),
               ("Accounts/front office", "Fee structure draft/activation review, partial payments, receipts, waiver/refund/reversal and drawer close/day-end reconciliation.", "Accountant/cashier; Principal approver; auditor."),
               ("Examination cell", "Main result entry, attendance/relaxation, supplementary attempt, correction request evidence, certificate draft.", "Exam coordinator; Principal with examination authority."),
               ("Student experience", "Activation, granted self-service views, own-data privacy, revocation.", "Synthetic student test account operated by QA/UAT proxy; no real student data."),
               ("Administration/technical", "Reports, audit views, upgrade/backup/outbox rehearsal, outage recovery and operational runbook.", "DBA/DevOps, security/privacy and product support.")],
              [3.6, 8.3, 5.5], size=8.0, first_col_bold=True, first_col_color=TEAL_DARK)
    add_heading(doc, "11.2 Release recommendation options", 2)
    add_table(doc, ["Decision", "Meaning and minimum condition"],
              [("GO", "All exit criteria in Chapter 6 met; zero open S1/S2; full P0 pass; UAT accepted; residual low risks documented. QA Lead signs final recommendation."),
               ("CONDITIONAL GO", "Only residual S3/S4 or agreed non-critical P1/P2 items remain, with named owner/date and explicit Product Owner risk acceptance; QA/Compliance confirm no unresolved P0 control or regulatory/privacy gap. Conditions recorded in the workbook sign-off sheet."),
               ("NO-GO", "Any open S1/S2, any failed/unexecuted P0 without approved N/A, material unresolved regulatory drift/decision affecting a P0 control, unreliable financial reconciliation, or evidence/independence concern. Release is held."),
               ("ABSTAIN / PENDING", "Mandatory signatory/evidence is unavailable; decision deferred. Record the missing item and reschedule; not a release approval.")],
              [3.2, 14.2], size=8.2, first_col_bold=True, first_col_color=TEAL_DARK)
    add_heading(doc, "11.3 Formal sign-off record", 2)
    body(doc, "Complete this table for the actual cycle. It mirrors the '11 Sign-off' sheet in the workbook, where execution counts auto-calculate and decisions are drop-down controlled.", size=8.5, italic=True, color=SLATE)
    add_table(doc, ["Role", "Name", "Decision", "Date (IST)", "Signature / comments"],
              [(r, "", "", "", "") for r in ["QA Lead", "Compliance / Regulatory Owner", "Product Owner", "Security / Privacy Reviewer", "Engineering / Release Manager", "UAT Representative"]],
              [4.4, 3.1, 2.8, 2.1, 5.0], size=8.6, first_col_bold=True, first_col_color=TEAL_DARK)
    body(doc, "", space_after=2)
    callout(doc, "Signature caveat",
            ["QA sign-off confirms the evidence against the recorded baseline and rule cards only. It does not itself certify statutory compliance, approve a production-deployment change or replace the data controller's/legal owner's obligations."],
            fill=PALE_TEAL, accent=TEAL, title_color=TEAL_DARK, body_size=9.0)


def build_assumptions(doc):
    doc.add_page_break()
    add_heading(doc, "12. Assumptions and limitations", 1)
    for aid, text in content.ASSUMPTIONS:
        p = doc.add_paragraph()
        p.paragraph_format.space_after = Pt(4)
        r1 = p.add_run(aid + "  ")
        set_run_font(r1, BODY_FONT, 9.5, TEAL_DARK, True)
        r2 = p.add_run(text)
        set_run_font(r2, BODY_FONT, 9.5, INK)
    add_heading(doc, "Limitations of this baseline", 2)
    for t in [
        "The suite was authored from the repository's controlled documentation and public official/ecosystem sources available on 22 December 2026. It was not produced by executing the application, and the repository's own historical test counts are not adopted as current evidence.",
        "Some source documents are live pages or downloadable PDFs whose rendering/availability can change. Where a rule depends on precise wording, the signed rule card/source copy retained by Compliance is the evidence copy. The workbook source register records what was used and caution notes.",
        "The test cases are designed to be executable, but exploratory testing remains necessary. Automating a case or passing its happy path does not prove adjacent workflow states, transaction correctness or regulatory interpretation.",
        "This pack does not contain legal advice, a DPIA, a penetration-test report, an accessibility conformance audit or an official DGT/State accreditation decision. Specialist reviews can be added as linked assurance inputs.",
    ]:
        bullet(doc, t, size=9.2)
    add_heading(doc, "Change control", 2)
    body(doc, "On any material change (rule/curriculum, scope, data model, fee/exam rule, role model, security boundary or build architecture), the QA Lead records the change, updates affected controls/cases, re-validates all mappings, increments the version and re-issues this pack. Previously executed evidence remains tied to the earlier baseline/version and is not silently relabelled.", size=9.2)


def build_appendix_sources(doc):
    doc.add_page_break()
    add_heading(doc, "Appendix A. Source register, URLs and evidence notes", 1)
    body(doc, "Public official/ecosystem sources were reviewed on 22 December 2026 (Asia/Kolkata). Use the versions/links below to re-verify before execution. A linked title is provided for each source; full URLs and caution notes are in the workbook's '09 Sources' sheet. SRC-13 is a drift-review source, not an oracle silently substituted for the older curriculum cited in the repository.", size=9.0)
    table = doc.add_table(rows=1, cols=4)
    table.style = "Table Grid"
    hdr = table.rows[0].cells
    for i, h in enumerate(["ID", "Source / date / publisher", "Link", "What it anchors / caution"]):
        hdr[i].text = h
    for s in content.SOURCES:
        cells = table.add_row().cells
        cells[0].text = s["id"]
        cells[1].text = f"{s['title']}\n{s['publisher']}  |  {s['date']}"
        cells[2].text = ""
        pp = cells[2].paragraphs[0]
        add_hyperlink(pp, "Open source ↗", s["url"], size=8.2, bold=True)
        cells[3].text = s["use"] + "\nCaution: " + s["caution"]
    set_col_widths(table, [1.15, 5.4, 2.2, 8.65])
    style_table_text(table, size=7.35, header_size=7.8, first_col_bold=True)
    # Put hyperlinks in slate-dark and adjust rows
    for r_idx, s in enumerate(content.SOURCES, 1):
        for p in table.rows[r_idx].cells[2].paragraphs:
            p.alignment = WD_ALIGN_PARAGRAPH.CENTER
        if r_idx % 2 == 0:
            for cell in table.rows[r_idx].cells:
                apply_cell_shading(cell, PALE)
    body(doc, "Internal controlled baseline (not external regulatory sources): " +
         "; ".join(f"{s['id']} — {s['title']}" for s in content.INTERNAL_SOURCES) + ".",
         size=8.0, color=SLATE, italic=True)
    add_heading(doc, "Source-use principles", 2)
    for t in [
        "Official DGT scheme/examination pages establish the national framework and that official certification is external. They are not evidence that this ERP implements any control; execution evidence is required separately.",
        "The DGT 2026 calendar/order and supplementary guidelines are annual/cycle-specific. Their values are treated as signed cycle rule-card data, not permanent constants. Re-verify before every new session or exam cycle.",
        "Bihar ITICAT/BCECEB material provides State reservation/domicile context for fields separately recorded by the ERP; it is not assumed to impose a private direct-admission quota. The open-decision register controls that boundary.",
        "DPDP Act and UIDAI material are included for privacy/security context only. This pack does not determine legal obligations or assert statutory compliance; legal/DPO review is separate.",
    ]:
        bullet(doc, t, size=8.7)


def build_appendix_execution(doc):
    doc.add_page_break()
    add_heading(doc, "Appendix B. Execution pack and quick-start checklist", 1)
    add_heading(doc, "B.1 Workbook map", 2)
    add_table(doc, ["Workbook sheet", "Purpose / how to use"],
              [("00 Read Me", "Purpose, status vocabulary, data-safety and independence notice."),
               ("01 Dashboard", "Auto-calculated execution/status/priority/module summaries and module chart; starts at all Not Run."),
               ("02 E2E Scenarios", "32 journeys with actors, preconditions, critical outcomes, exit state, controls and priority."),
               ("03 Test Cases", "212 detailed cases with drop-down status/automation controls and evidence fields; primary execution sheet."),
               ("04 Regulatory Traceability", "33 controls mapped to source refs, scenarios, complete case-ID sets and counts."),
               ("05 Decision Tables", "Admission eligibility, reservation, assessment pass and fee lifecycle rule extracts."),
               ("06 Test Data Packs", "Controlled synthetic data design TD-00 to TD-10."),
               ("07 Permissions Matrix", "Capability → required permission → role eligibility → expected denial."),
               ("08 Open Decisions", "13 unresolved items, gap, QA treatment, controls and scenarios."),
               ("09 Sources", "16 public official/ecosystem sources with full links/cautions plus 8 internal baseline docs."),
               ("10 Defect Log", "Blank template with severity/priority/status/retest drop-downs; do not pre-fill fabricated defects."),
               ("11 Sign-off", "Cycle identity, auto-calculated results, quality gates and formal decision/signature table."),
               ("12 Execution Cycles", "Cycle log template for smoke, functional, depth, regression, UAT and operational rehearsals.")],
              [4.3, 13.1], size=8.1, first_col_bold=True, first_col_color=TEAL_DARK)
    add_heading(doc, "B.2 Quick-start checklist for the test lead", 2)
    for i, t in enumerate([
        "Open the workbook and record cycle identity/build/commit/environment/data snapshot/rule-card version in '11 Sign-off'.",
        "Verify all cases are Not Run and the dashboard totals reconcile (212 cases; 115 P0/82 P1/15 P2; 33 controls; 32 scenarios).",
        "Attach the signed rule-card pack/current sources to the cycle record; resolve or block items in '08 Open Decisions'. Review the drift-watch items in Chapter 3.3.",
        "Confirm isolated environment, test data, mail sink, clock control (if needed), backup/snapshot and access credentials. Do not proceed if production PII or a shared clock is in use.",
        "Run smoke/access gate first (P2 schedule). Stop on S1/S2. Then execute '03 Test Cases' in priority order; attach privacy-safe evidence reference to each case.",
        "For any Fail, log a defect in '10 Defect Log', link the case/control, set the case to Fail (not Blocked) and escalate by severity. For a genuine prerequisite/oracle gap use Blocked and name owner/date.",
        "Reconcile financial and regulatory state independently after E2E scenarios; ensure zero unexplained variance before recommending release.",
        "Require QA Lead + Compliance + Product + Security + Engineering + UAT sign-off with rule-card version, build and date; save the final report and archive evidence.",
    ], 1):
        p = doc.add_paragraph()
        p.paragraph_format.space_after = Pt(3)
        p.paragraph_format.left_indent = Cm(0.2)
        p.paragraph_format.first_line_indent = Cm(-0.2)
        r = p.add_run(f"☐  {t}")
        set_run_font(r, BODY_FONT, 8.9, INK)
    add_heading(doc, "B.3 Companion file manifest (baseline v1.0)", 2)
    add_table(doc, ["File", "Role"],
              [("Master plan & scenario suite — DOCX and PDF", "This controlled narrative plan and scenario suite (32 pages in PDF)."),
               ("Detailed test-case workbook — XLSX", "Execution workbook with 13 sheets (detail, traceability, decision tables, templates)."),
               ("Test-case import — CSV", "UTF-8 CSV of the 212 case-design columns and default Not Run status for test-management import."),
               ("Deliverables README — MD", "Reading guide, manifest and file/revalidation notes.")],
              [8.2, 9.2], size=8.3, first_col_bold=True, first_col_color=TEAL_DARK)
    body(doc, "", space_after=4)
    callout(doc, "End of controlled document",
            ["ITIERP-QA-E2E-001  •  Version 1.0  •  Baseline date 22 December 2026  •  Design baseline, not an execution record. Re-verify current official sources before relying on any rule."],
            fill=NAVY, accent=GOLD, title_color=GOLD_LIGHT, body_size=8.7, body_color="E6EDF3")


def setup_doc():
    doc = Document()
    setup_styles(doc)
    sec = doc.sections[0]
    sec.orientation = WD_ORIENT.PORTRAIT
    sec.page_width, sec.page_height = Cm(21.0), Cm(29.7)
    sec.left_margin = sec.right_margin = Cm(1.80)
    sec.top_margin = Cm(1.65)
    sec.bottom_margin = Cm(1.55)
    sec.header_distance = Cm(0.65)
    sec.footer_distance = Cm(0.6)
    sec.different_first_page_header_footer = True
    add_page_number_footer(sec, first_page_blank=True)
    # Clear first-page header/footer content so the cover is clean.
    for p in sec.first_page_header.paragraphs:
        p.text = ""
    for p in sec.first_page_footer.paragraphs:
        p.text = ""
    doc.core_properties.title = "ITI ERP — End-to-End QA Master Plan and Scenario Suite v1.0"
    doc.core_properties.subject = "Regulatory-aligned end-to-end QA plan, scenario suite and detailed test design for Bihar private ITI ERP (CTS)"
    doc.core_properties.author = "Senior QA Lead — ITI ERP QA"
    doc.core_properties.keywords = "ITI ERP, DGT, MSDE, NCVT, NCVET, SIDH, CTS, Bihar, QA, test plan, test scenarios"
    doc.core_properties.comments = "Controlled QA baseline dated 22 December 2026. Independent QA artefact; not a Government publication. Design baseline, not an execution record."
    return doc


def main():
    # Structural validation so narrative/traces cannot drift from the workbook source.
    assert len(CASES) == 212, len(CASES)
    assert len(content.E2E) == 32
    assert len(content.CONTROLS) == 33
    assert len(content.OPEN_ITEMS) == 13
    doc = setup_doc()
    build_cover(doc, doc.sections[0])
    doc.add_page_break()
    build_document_control(doc)
    build_contents(doc)
    build_executive_summary(doc)
    build_scope(doc)
    build_regulatory(doc)
    build_strategy(doc)
    build_environments(doc)
    build_criteria(doc)
    build_governance(doc)
    build_scenarios(doc)
    build_detailed(doc)
    build_defects(doc)
    build_signoff_uat(doc)
    build_assumptions(doc)
    build_appendix_sources(doc)
    build_appendix_execution(doc)
    doc.save(DOCX_PATH)
    print(f"Wrote {DOCX_PATH} ({DOCX_PATH.stat().st_size:,} bytes)")
    print(f"Paragraphs: {len(doc.paragraphs)}; tables: {len(doc.tables)}; sections: {len(doc.sections)}")


if __name__ == "__main__":
    main()
