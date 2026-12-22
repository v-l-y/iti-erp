"""Build the controlled detailed-test-case workbook and import CSV."""
from __future__ import annotations

import csv
import math
import sys
from collections import Counter, defaultdict
from pathlib import Path

from openpyxl import Workbook
from openpyxl.chart import BarChart, Reference
from openpyxl.formatting.rule import CellIsRule
from openpyxl.styles import Alignment, Border, Font, PatternFill, Side
from openpyxl.utils import get_column_letter
from openpyxl.worksheet.datavalidation import DataValidation

import cases_admission as ca
import cases_auth_core_acad as caca
import cases_exam_cert as cec
import cases_fees as cf
import cases_sidh as cs
import cases_stu_sec_rpt_ops_ux as css
import content_sources as content

WORKSPACE = Path(__file__).resolve().parents[3]
ROOT = WORKSPACE / "ITI_ERP_QA_v1.0"
ROOT.mkdir(parents=True, exist_ok=True)
XLSX_PATH = ROOT / "ITI_ERP_Detailed_Test_Cases_v1.0.xlsx"
CSV_PATH = ROOT / "ITI_ERP_Test_Cases_Import_v1.0.csv"

CASES = caca.CASES + ca.CASES + cs.CASES + cf.CASES + cec.CASES + css.CASES

NAVY = "0B1F33"
TEAL = "0F766E"
TEAL_LIGHT = "DDEFEA"
GOLD = "B7791F"
GOLD_LIGHT = "FBEDD4"
INK = "172B4D"
SLATE = "475467"
LINE = "D0D5DD"
PALE = "F5F7FA"
PALE_TEAL = "EFF8F6"
WHITE = "FFFFFF"
RED = "B42318"
RED_LIGHT = "FEE4E2"
GREEN = "067647"
GREEN_LIGHT = "DCFAE6"
AMBER = "B54708"
AMBER_LIGHT = "FEF0C7"
BLUE_LIGHT = "DBEAFE"

THIN = Side(style="thin", color=LINE)
BORDER = Border(left=THIN, right=THIN, top=THIN, bottom=THIN)
TOP_ALIGN = Alignment(vertical="top", wrap_text=True)
CENTER_ALIGN = Alignment(vertical="center", horizontal="center", wrap_text=True)


def rgb(hex_color: str) -> PatternFill:
    return PatternFill("solid", fgColor=hex_color)


def font(size=10, color=INK, bold=False, italic=False, name="Calibri"):
    return Font(name=name, size=size, color=color, bold=bold, italic=italic)


def put(ws, row, col, value, *, bold=False, color=INK, size=10, fill=None, align=TOP_ALIGN,
        border=False, italic=False):
    cell = ws.cell(row=row, column=col, value=value)
    cell.font = font(size=size, color=color, bold=bold, italic=italic)
    cell.alignment = align
    if fill:
        cell.fill = rgb(fill)
    if border:
        cell.border = BORDER
    return cell


def merge_text(ws, row, start_col, end_col, value, *, bold=False, color=INK, size=10,
               fill=None, height=None, align=TOP_ALIGN, italic=False):
    ws.merge_cells(start_row=row, start_column=start_col, end_row=row, end_column=end_col)
    cell = put(ws, row, start_col, value, bold=bold, color=color, size=size, fill=fill, align=align, italic=italic)
    if fill:
        for c in range(start_col, end_col + 1):
            ws.cell(row=row, column=c).fill = rgb(fill)
    if height:
        ws.row_dimensions[row].height = height
    return cell


def sheet_title(ws, title, subtitle, ncols):
    ws.merge_cells(start_row=1, start_column=1, end_row=1, end_column=ncols)
    c = put(ws, 1, 1, title, bold=True, color=WHITE, size=20, fill=NAVY,
            align=Alignment(vertical="center"))
    for col in range(1, ncols + 1):
        ws.cell(row=1, column=col).fill = rgb(NAVY)
    ws.row_dimensions[1].height = 34
    ws.merge_cells(start_row=2, start_column=1, end_row=2, end_column=ncols)
    put(ws, 2, 1, subtitle, color=SLATE, size=10, italic=True, fill=PALE,
        align=Alignment(vertical="center", wrap_text=True))
    for col in range(1, ncols + 1):
        ws.cell(row=2, column=col).fill = rgb(PALE)
    ws.row_dimensions[2].height = 30


def table_header(ws, row, headers, widths=None, color=TEAL, font_color=WHITE):
    for j, h in enumerate(headers, 1):
        c = put(ws, row, j, h, bold=True, color=font_color, size=10, fill=color,
                align=Alignment(vertical="center", horizontal="center", wrap_text=True), border=True)
    ws.row_dimensions[row].height = 32
    if widths:
        for j, w in enumerate(widths, 1):
            ws.column_dimensions[get_column_letter(j)].width = w


def style_data_row(ws, row, ncols, alt=False, height=None, aligns=None):
    for col in range(1, ncols + 1):
        cell = ws.cell(row=row, column=col)
        cell.border = BORDER
        cell.alignment = (aligns[col - 1] if aligns else TOP_ALIGN)
        if alt:
            cell.fill = rgb(PALE)
    if height:
        ws.row_dimensions[row].height = height


def auto_height(texts, widths, min_height=18, line_pt=13.2, max_height=260):
    lines = 1
    for value, width in zip(texts, widths):
        s = "" if value is None else str(value)
        cpl = max(6, int(width * 1.05))
        n = 0
        for part in s.split("\n"):
            n += max(1, math.ceil(len(part) / cpl))
        lines = max(lines, n)
    return min(max_height, max(min_height, lines * line_pt + 5))


def page_setup(ws, orientation="landscape", fit_width=1, print_titles=None):
    ws.page_setup.orientation = orientation
    ws.page_setup.paperSize = ws.PAPERSIZE_A4
    ws.page_setup.fitToWidth = fit_width
    ws.page_setup.fitToHeight = 0
    ws.sheet_properties.pageSetUpPr.fitToPage = True
    ws.page_margins.left = 0.25
    ws.page_margins.right = 0.25
    ws.page_margins.top = 0.45
    ws.page_margins.bottom = 0.45
    if print_titles:
        ws.print_title_rows = print_titles
    ws.oddFooter.center.text = "ITI ERP QA Pack v1.0 | &A | Page &P of &N"
    ws.oddFooter.center.size = 8
    ws.oddFooter.center.color = SLATE


def add_list_validation(ws, cell_range, values, title):
    dv = DataValidation(type="list", formula1='"' + ",".join(values) + '"', allow_blank=True,
                        showDropDown=False, showErrorMessage=True, errorTitle=title,
                        error="Choose a value from the list.")
    ws.add_data_validation(dv)
    dv.add(cell_range)
    return dv


def add_case_conditional_formatting(ws, last_row):
    red_fill, red_font = rgb(RED_LIGHT), font(color=RED, bold=True)
    amber_fill, amber_font = rgb(AMBER_LIGHT), font(color=AMBER, bold=True)
    green_fill, green_font = rgb(GREEN_LIGHT), font(color=GREEN, bold=True)
    blue_fill, blue_font = rgb(BLUE_LIGHT), font(color="1D4ED8", bold=True)
    for col, value, fill, fnt in [
        ("F", "P0", red_fill, red_font), ("F", "P1", amber_fill, amber_font),
        ("N", "Pass", green_fill, green_font), ("N", "Fail", red_fill, red_font),
        ("N", "Blocked", amber_fill, amber_font), ("N", "In Progress", blue_fill, blue_font),
    ]:
        ws.conditional_formatting.add(
            f"{col}5:{col}{last_row}",
            CellIsRule(operator="equal", formula=[f'"{value}"'], fill=fill, font=fnt),
        )


def build_readme(wb, data):
    ws = wb.active
    ws.title = "00 Read Me"
    ws.sheet_view.showGridLines = False
    ws.sheet_properties.tabColor = NAVY
    widths = [34, 18, 18, 18, 18, 18, 18, 18]
    for i, w in enumerate(widths, 1):
        ws.column_dimensions[get_column_letter(i)].width = w
    merge_text(ws, 1, 1, 8, "ITI ERP  |  DETAILED TEST CASE PACK", bold=True, color=WHITE, size=24,
               fill=NAVY, height=48, align=Alignment(vertical="center"))
    merge_text(ws, 2, 1, 8,
               "Controlled QA baseline v1.0  •  Bihar private-ITI CTS scope  •  Baseline date: 22 December 2026  •  Not an execution record",
               color=SLATE, size=11, fill=PALE, height=26, align=Alignment(vertical="center"))
    merge_text(ws, 4, 1, 8,
               "PURPOSE AND STATUS",
               bold=True, color=TEAL, size=12, fill=PALE_TEAL, height=24, align=Alignment(vertical="center"))
    merge_text(ws, 5, 1, 8,
               "This workbook is the controlled, execution-ready companion to the ITI ERP End-to-End QA Master Plan and Scenario Suite. "
               "It contains detailed test cases, E2E scenarios, decision tables, permissions, regulatory traceability, source register and blank execution templates. "
               "All cases are in status NOT RUN: this is a design baseline, not evidence that the current build passes.",
               size=11, height=48)
    merge_text(ws, 7, 1, 8,
               "AT A GLANCE",
               bold=True, color=TEAL, size=12, fill=PALE_TEAL, height=24, align=Alignment(vertical="center"))
    metrics = [
        ("Detailed test cases", len(data["cases"])),
        ("End-to-end scenarios", len(content.E2E)),
        ("Testable controls", len(content.CONTROLS)),
        ("P0 critical cases", sum(1 for c in data["cases"] if c["priority"] == "P0")),
        ("P1 high cases", sum(1 for c in data["cases"] if c["priority"] == "P1")),
        ("Open regulatory/business decisions", len(content.OPEN_ITEMS)),
        ("Official / ecosystem sources reviewed", len(content.SOURCES)),
    ]
    r = 8
    for label, value in metrics:
        ws.merge_cells(start_row=r, start_column=1, end_row=r, end_column=2)
        put(ws, r, 1, label, bold=True, border=True, fill=PALE)
        ws.cell(r, 2).border = BORDER
        ws.merge_cells(start_row=r, start_column=3, end_row=r, end_column=8)
        put(ws, r, 3, value, bold=True, size=13, color=TEAL, border=True)
        for c in range(3, 9):
            ws.cell(r, c).border = BORDER
        ws.row_dimensions[r].height = 21
        r += 1

    r += 1
    merge_text(ws, r, 1, 8, "HOW TO USE THIS WORKBOOK", bold=True, color=TEAL, size=12,
               fill=PALE_TEAL, height=24, align=Alignment(vertical="center"))
    r += 1
    steps = [
        "1  Read '02 E2E Scenarios' to understand the 32 end-to-end journeys and the linked case evidence they require.",
        "2  Execute '03 Test Cases' in priority order (P0 → P1 → P2). Record the build/commit, environment, status, actual result, evidence reference, tester and date for every case.",
        "3  Use '05 Decision Tables' and '06 Test Data Packs' only after Compliance has signed the current rule card for each dynamic value. Test IDs are synthetic and non-official.",
        "4  Keep '04 Regulatory Traceability' and '08 Open Decisions' open during triage. A gap in an open decision is not automatically a defect; a false official claim or an unsafe guess is.",
        "5  Raise defects in '10 Defect Log', link failed cases, and record release approvals in '11 Sign-off'. '09 Sources' is the evidence index for regulatory traceability.",
        "6  Re-baseline this pack whenever DGT/State rules, the curriculum edition, application scope or fee/exam logic changes. Update version/date and re-run impact analysis.",
    ]
    for s in steps:
        merge_text(ws, r, 1, 8, s, size=10, height=30)
        r += 1

    r += 1
    merge_text(ws, r, 1, 8, "STATUS VOCABULARY (use the drop-down in '03 Test Cases')", bold=True,
               color=TEAL, size=12, fill=PALE_TEAL, height=24, align=Alignment(vertical="center"))
    r += 1
    vocab = [
        ("Not Run", "No execution evidence yet; default state for this baseline."),
        ("In Progress", "Execution started; evidence not complete."),
        ("Pass", "Actual result met every expected result with evidence on the recorded build/environment."),
        ("Fail", "One or more expected results differed; a defect or incident must be linked."),
        ("Blocked", "Cannot execute due to an unmet prerequisite, environment issue or unresolved regulatory oracle; record the blocker and owner."),
        ("Deferred", "Consciously not executed in this cycle; record risk acceptance/owner and target cycle."),
        ("Not Applicable", "Not applicable to the recorded build/scope; record why (do not use to hide a failing in-scope control)."),
    ]
    for label, desc in vocab:
        put(ws, r, 1, label, bold=True, border=True, fill=PALE)
        ws.merge_cells(start_row=r, start_column=2, end_row=r, end_column=8)
        put(ws, r, 2, desc, border=True)
        for c in range(2, 9):
            ws.cell(r, c).border = BORDER
        ws.row_dimensions[r].height = 25
        r += 1

    r += 1
    merge_text(ws, r, 1, 8,
               "TEST-DATA AND SAFETY GUARDRAILS",
               bold=True, color=AMBER, size=12, fill=AMBER_LIGHT, height=24, align=Alignment(vertical="center"))
    r += 1
    guardrails = [
        "Synthetic only: never use a real trainee's Aadhaar, APAAR, mobile, email, photograph, certificate, fee record or other personal data. Use reserved test domains and clearly synthetic official-reference doubles in isolated environments only.",
        "Never upload the ERP's synthetic records to DET/SIDH/NCVT MIS or any Government portal. QA does not operate official portals. An SRN/PRN/SRN-like value entered in an isolated test is an observation fixture, not a real identifier.",
        "Do not test on production or a shared staging clock. Positive time-bound admissions may need an approved clock-controlled isolated environment because the 2026 regular window closed on 15-Oct-2026 (as at baseline date).",
        "Evidence must be privacy-safe: redact full Aadhaar, tokens, passwords and unnecessary PII from screenshots/logs; store raw evidence only in the approved evidence repository.",
    ]
    for g in guardrails:
        merge_text(ws, r, 1, 8, "•  " + g, size=10, height=32)
        r += 1

    r += 1
    merge_text(ws, r, 1, 8,
               "INDEPENDENCE NOTICE — READ BEFORE RELYING ON THIS PACK",
               bold=True, color=WHITE, size=12, fill=RED, height=24, align=Alignment(vertical="center"))
    r += 1
    merge_text(ws, r, 1, 8,
               "This is an independent, professional QA artefact aligned to public DGT/MSDE, NCVT/NCVET, SIDH and Bihar State sources as reviewed on 22-Dec-2026. "
               "It is not issued, endorsed or certified by DGT, MSDE, NCVT, NCVET, SIDH, BCECEB or any Government authority. It is not legal advice. "
               "Official schemes/circulars change; the live source register and signed rule cards govern execution. 'Compliant' is not a QA pass status—only evidence against the current approved rule card is.",
               size=10, height=72)
    r += 1
    merge_text(ws, r, 1, 8,
               "Built from: repository baseline docs (MASTER_BLUEPRINT, MASTER_WORKFLOW, SIDH_INTEGRATION, OPEN_DECISIONS, API_CONTRACT, PERMISSIONS, module blueprints) and the official/ecosystem source register in '09 Sources'.",
               color=SLATE, size=9, italic=True, height=28)
    ws.freeze_panes = "A4"
    page_setup(ws, "portrait")
    ws.print_area = f"A1:H{r}"


def build_dashboard(wb):
    ws = wb.create_sheet("01 Dashboard")
    ws.sheet_view.showGridLines = False
    ws.sheet_properties.tabColor = TEAL
    sheet_title(ws, "Execution dashboard", "Auto-calculated from '03 Test Cases'. Update the Execution Status column; no figures here are claims of current test results.", 9)
    ws.column_dimensions["A"].width = 40
    for col in "BCDEFGHI":
        ws.column_dimensions[col].width = 13
    last = 4 + len(CASES)
    tc = "'03 Test Cases'"
    merge_text(ws, 4, 1, 3, "STATUS SNAPSHOT", bold=True, color=TEAL, size=11, fill=PALE_TEAL,
               height=22, align=Alignment(vertical="center"))
    statuses = ["Not Run", "In Progress", "Pass", "Fail", "Blocked", "Deferred", "Not Applicable"]
    put(ws, 5, 1, "Execution status", bold=True, color=WHITE, fill=TEAL, border=True)
    put(ws, 5, 2, "Cases", bold=True, color=WHITE, fill=TEAL, border=True)
    put(ws, 5, 3, "% of suite", bold=True, color=WHITE, fill=TEAL, border=True)
    for i, st in enumerate(statuses, 6):
        put(ws, i, 1, st, border=True, fill=PALE if i % 2 == 0 else None)
        put(ws, i, 2, f'=COUNTIF({tc}!$N$5:$N${last},A{i})', border=True)
        put(ws, i, 3, f'=IF($B$13=0,0,B{i}/$B$13)', border=True).number_format = "0%"
    put(ws, 13, 1, "Total cases", bold=True, border=True, fill=PALE_TEAL)
    put(ws, 13, 2, f"=SUM(B6:B12)", bold=True, border=True, fill=PALE_TEAL)
    put(ws, 13, 3, f"=IF(B13=0,0,SUM(C6:C12))", bold=True, border=True, fill=PALE_TEAL).number_format = "0%"

    merge_text(ws, 4, 5, 9, "PRIORITY SNAPSHOT", bold=True, color=TEAL, size=11, fill=PALE_TEAL,
               height=22, align=Alignment(vertical="center"))
    put(ws, 5, 5, "Priority", bold=True, color=WHITE, fill=TEAL, border=True)
    put(ws, 5, 6, "Cases", bold=True, color=WHITE, fill=TEAL, border=True)
    put(ws, 5, 7, "Pass", bold=True, color=WHITE, fill=TEAL, border=True)
    put(ws, 5, 8, "Fail", bold=True, color=WHITE, fill=TEAL, border=True)
    put(ws, 5, 9, "Not run", bold=True, color=WHITE, fill=TEAL, border=True)
    for i, p in enumerate(["P0", "P1", "P2"], 6):
        put(ws, i, 5, p, bold=True, border=True, fill=PALE)
        put(ws, i, 6, f'=COUNTIF({tc}!$F$5:$F${last},E{i})', border=True)
        put(ws, i, 7, f'=COUNTIFS({tc}!$F$5:$F${last},E{i},{tc}!$N$5:$N${last},"Pass")', border=True)
        put(ws, i, 8, f'=COUNTIFS({tc}!$F$5:$F${last},E{i},{tc}!$N$5:$N${last},"Fail")', border=True)
        put(ws, i, 9, f'=COUNTIFS({tc}!$F$5:$F${last},E{i},{tc}!$N$5:$N${last},"Not Run")', border=True)
    put(ws, 9, 5, "All", bold=True, border=True, fill=PALE_TEAL)
    for c in range(6, 10):
        put(ws, 9, c, f"=SUM({get_column_letter(c)}6:{get_column_letter(c)}8)", bold=True, border=True, fill=PALE_TEAL)
    merge_text(ws, 11, 5, 9,
               "Pass rate = Pass ÷ cases attempted (anything other than Not Run or Deferred). "
               "A high Pass count is not release approval: zero open S1/S2 defects and exit criteria in the QC plan also apply.",
               size=9, color=SLATE, italic=True, height=30)

    merge_text(ws, 15, 1, 9, "MODULE COVERAGE", bold=True, color=TEAL, size=11, fill=PALE_TEAL,
               height=22, align=Alignment(vertical="center"))
    headers = ["Module", "Cases", "P0", "P1", "P2", "Not Run", "Pass", "Fail", "Blocked"]
    for j, h in enumerate(headers, 1):
        put(ws, 16, j, h, bold=True, color=WHITE, fill=TEAL, border=True,
            align=Alignment(vertical="center", horizontal="center", wrap_text=True))
    modules = list(dict.fromkeys(c["module"] for c in CASES))
    counts = Counter(c["module"] for c in CASES)
    start = 17
    for i, m in enumerate(modules, start):
        put(ws, i, 1, m, border=True, fill=PALE)
        put(ws, i, 2, f'=COUNTIF({tc}!$B$5:$B${last},A{i})', border=True)
        for j, p in enumerate(["P0", "P1", "P2"], 3):
            put(ws, i, j, f'=COUNTIFS({tc}!$B$5:$B${last},A{i},{tc}!$F$5:$F${last},"{p}")', border=True)
        put(ws, i, 6, f'=COUNTIFS({tc}!$B$5:$B${last},A{i},{tc}!$N$5:$N${last},"Not Run")', border=True)
        put(ws, i, 7, f'=COUNTIFS({tc}!$B$5:$B${last},A{i},{tc}!$N$5:$N${last},"Pass")', border=True)
        put(ws, i, 8, f'=COUNTIFS({tc}!$B$5:$B${last},A{i},{tc}!$N$5:$N${last},"Fail")', border=True)
        put(ws, i, 9, f'=COUNTIFS({tc}!$B$5:$B${last},A{i},{tc}!$N$5:$N${last},"Blocked")', border=True)
        ws.row_dimensions[i].height = 20
    total_row = start + len(modules)
    put(ws, total_row, 1, "Total", bold=True, border=True, fill=PALE_TEAL)
    for c in range(2, 10):
        put(ws, total_row, c, f"=SUM({get_column_letter(c)}{start}:{get_column_letter(c)}{total_row-1})",
            bold=True, border=True, fill=PALE_TEAL)

    # Add a visual chart for case volume by module using a small helper block.
    chart_col = 11
    ws.column_dimensions[get_column_letter(chart_col)].width = 32
    ws.column_dimensions[get_column_letter(chart_col + 1)].width = 10
    put(ws, 15, chart_col, "Chart data (static case count)", bold=True, color=SLATE, size=9)
    put(ws, 16, chart_col, "Module", bold=True, color=WHITE, fill=TEAL, border=True)
    put(ws, 16, chart_col + 1, "Cases", bold=True, color=WHITE, fill=TEAL, border=True)
    for i, m in enumerate(modules, 17):
        put(ws, i, chart_col, m, border=True, size=9)
        put(ws, i, chart_col + 1, counts[m], border=True, size=9)
    chart = BarChart()
    chart.type = "bar"
    chart.style = 10
    chart.title = "Detailed cases by module"
    chart.y_axis.title = ""
    chart.x_axis.title = "Cases"
    chart.height = 9.5
    chart.width = 17.5
    chart.legend = None
    data_ref = Reference(ws, min_col=chart_col + 1, min_row=16, max_row=16 + len(modules))
    cats_ref = Reference(ws, min_col=chart_col, min_row=17, max_row=16 + len(modules))
    chart.add_data(data_ref, titles_from_data=True)
    chart.set_categories(cats_ref)
    ws.add_chart(chart, "K3")
    page_setup(ws, "landscape")
    ws.freeze_panes = "A17"


def build_scenarios(wb):
    ws = wb.create_sheet("02 E2E Scenarios")
    ws.sheet_view.showGridLines = False
    ws.sheet_properties.tabColor = TEAL
    headers = ["Scenario ID", "Phase", "Scenario", "Primary actors", "Objective / what is being proven",
               "Preconditions / starting state", "Critical expected outcomes", "Exit state / evidence", "Controls", "Priority"]
    widths = [12, 14, 30, 27, 52, 42, 58, 38, 22, 10]
    sheet_title(ws, "End-to-end scenario suite",
                "32 regulatory-aligned journeys. Scenario narratives and detailed acceptance checks are in the QC master plan; linked test cases are in '04 Regulatory Traceability' and column L of '03 Test Cases'.", len(headers))
    table_header(ws, 4, headers, widths)
    ws.freeze_panes = "C5"
    ws.auto_filter.ref = f"A4:J{4+len(content.E2E)}"
    case_lookup = defaultdict(list)
    for c in CASES:
        for e in c["e2e"]:
            case_lookup[e].append(c["id"])
    for i, row in enumerate(content.E2E, 5):
        sid, phase, title, actors, obj, pre, critical, exit_state, rc, prio = row
        vals = [sid, phase, title, actors, obj, pre, critical, exit_state, rc, prio]
        for j, v in enumerate(vals, 1):
            put(ws, i, j, v, border=True, bold=(j == 1), size=9.2 if j in (5, 6, 7, 8) else 9.5,
                color=INK, fill=PALE if i % 2 == 0 else None)
        ws.cell(i, 1).alignment = Alignment(vertical="top", horizontal="center", wrap_text=True)
        ws.cell(i, 10).alignment = CENTER_ALIGN
        ws.cell(i, 10).font = font(size=10, bold=True, color=(RED if prio == "P0" else AMBER if prio == "P1" else SLATE))
        ws.row_dimensions[i].height = auto_height(vals, widths, min_height=48, line_pt=11.7, max_height=150)
    # Conditional format priority
    for value, fill, fnt in [("P0", RED_LIGHT, font(color=RED, bold=True)), ("P1", AMBER_LIGHT, font(color=AMBER, bold=True))]:
        ws.conditional_formatting.add(f"J5:J{4+len(content.E2E)}", CellIsRule(operator="equal", formula=[f'"{value}"'], fill=rgb(fill), font=fnt))
    page_setup(ws, "landscape", print_titles="1:4")


def build_cases(wb):
    ws = wb.create_sheet("03 Test Cases")
    ws.sheet_view.showGridLines = False
    ws.sheet_properties.tabColor = GOLD
    headers = [
        "Case ID", "Module", "Title", "Objective", "Type", "Priority", "Role / Actor",
        "Preconditions & Test Data", "Test Steps", "Expected Result", "Regulatory Controls",
        "E2E Scenarios", "Automation", "Execution Status", "Actual Result / Evidence Ref",
        "Defect ID", "Executed By", "Executed On", "Notes / Blockers",
    ]
    widths = [12, 23, 36, 42, 13, 9, 25, 46, 62, 64, 23, 15, 12, 15, 28, 12, 15, 13, 24]
    sheet_title(ws, "Detailed test cases",
                "212 executable cases. Enter status and evidence only for the recorded build and approved rule-card baseline. P0 Critical • P1 High • P2 Medium. All initial statuses are Not Run.", len(headers))
    table_header(ws, 4, headers, widths)
    first, last = 5, 4 + len(CASES)
    ws.freeze_panes = "C5"
    ws.auto_filter.ref = f"A4:S{last}"
    for i, c in enumerate(CASES, first):
        vals = [c["id"], c["module"], c["title"], c["objective"], c["type"], c["priority"], c["role"],
                c["data"], c["steps"], c["expected"], "; ".join(c["rc"]), "; ".join(c["e2e"]),
                c["automation"], "Not Run", "", "", "", "", ""]
        for j, v in enumerate(vals, 1):
            put(ws, i, j, v, border=True, size=9.3 if j in (8, 9, 10) else 9.5,
                bold=(j in (1, 6)), fill=PALE if i % 2 == 0 else None,
                color=INK)
        for j in (1, 5, 6, 12, 13, 14):
            ws.cell(i, j).alignment = CENTER_ALIGN
        ws.row_dimensions[i].height = auto_height(vals[:14], widths[:14], min_height=48, line_pt=11.8, max_height=240)
    add_list_validation(ws, f"N5:N{last}", ["Not Run", "In Progress", "Pass", "Fail", "Blocked", "Deferred", "Not Applicable"], "Execution status")
    add_list_validation(ws, f"M5:M{last}", ["Yes", "Partial", "No"], "Automation")
    add_list_validation(ws, f"F5:F{last}", ["P0", "P1", "P2"], "Priority")
    add_case_conditional_formatting(ws, last)
    # Shade editable result columns to show where execution evidence is entered.
    for row in ws.iter_rows(min_row=first, max_row=last, min_col=14, max_col=19):
        for cell in row:
            if cell.fill.fgColor.rgb in ("00F5F7FA", "00000000", "FFFFFFFF", None) or cell.fill.patternType is None:
                cell.fill = rgb("FFFDF5")
    page_setup(ws, "landscape", print_titles="1:4")
    return first, last


def build_traceability(wb, first_case_row, last_case_row):
    ws = wb.create_sheet("04 Regulatory Traceability")
    ws.sheet_view.showGridLines = False
    ws.sheet_properties.tabColor = TEAL
    headers = ["Control ID", "Domain", "Testable control statement", "Class / basis", "Source refs",
               "Linked E2E scenarios", "Linked test cases (all mapped)", "Case count", "P0 cases", "Coverage status"]
    widths = [11, 25, 76, 23, 22, 22, 80, 9, 9, 18]
    sheet_title(ws, "Regulatory and assurance traceability matrix",
                "Every control maps to at least one detailed case and E2E scenario. 'Coverage status' means the case set has been designed, not executed. Confirm dynamic official values via signed rule cards.", len(headers))
    table_header(ws, 4, headers, widths)
    ws.freeze_panes = "D5"
    for i, (rc, domain, stmt, klass, srcs) in enumerate(content.CONTROLS, 5):
        linked = [c for c in CASES if rc in c["rc"]]
        scens = sorted({e for c in linked for e in c["e2e"]})
        rc_srcs = srcs
        vals = [rc, domain, stmt, klass, "; ".join(rc_srcs), "; ".join(scens),
                "; ".join(c["id"] for c in linked), len(linked), sum(1 for c in linked if c["priority"] == "P0"), "Designed — not executed"]
        for j, v in enumerate(vals, 1):
            put(ws, i, j, v, border=True, size=9.2 if j in (3, 7) else 9.5, bold=(j == 1), fill=PALE if i % 2 == 0 else None)
        for j in (1, 8, 9):
            ws.cell(i, j).alignment = CENTER_ALIGN
        ws.row_dimensions[i].height = auto_height([stmt, "; ".join(scens), "; ".join(c["id"] for c in linked)], [76, 22, 80], min_height=36, line_pt=11.7, max_height=130)
    ws.auto_filter.ref = f"A4:J{4+len(content.CONTROLS)}"
    page_setup(ws, "landscape", print_titles="1:4")


def build_decision_tables(wb):
    ws = wb.create_sheet("05 Decision Tables")
    ws.sheet_view.showGridLines = False
    ws.sheet_properties.tabColor = TEAL
    merge_text(ws, 1, 1, 4, "Decision tables and rule-card extracts", bold=True, color=WHITE, size=20, fill=NAVY, height=36,
               align=Alignment(vertical="center"))
    merge_text(ws, 2, 1, 4,
               "Illustrative values are fixture/oracle guidance transcribed from the project baseline and public DGT notices. Compliance must sign the current rule card before execution; where a circular and project rule differ, the official circular/legal interpretation governs until formally resolved.",
               color=SLATE, size=10, italic=True, fill=PALE, height=38)
    widths = [36, 58, 50, 48]
    for j, w in enumerate(widths, 1):
        ws.column_dimensions[get_column_letter(j)].width = w
    r = 4
    for title, rows in content.DECISION_TABLES.items():
        merge_text(ws, r, 1, 4, title, bold=True, color=WHITE, size=12, fill=TEAL, height=26, align=Alignment(vertical="center"))
        r += 1
        for j, h in enumerate(["Condition / question", "Expected outcome / valid values", "Invalid / contrary case", "Evidence or rule note"], 1):
            put(ws, r, j, h, bold=True, color=WHITE, fill=NAVY, border=True, align=CENTER_ALIGN)
        r += 1
        for row in rows:
            for j, v in enumerate(row, 1):
                put(ws, r, j, v, border=True, size=9.7, fill=PALE if r % 2 == 0 else None)
            ws.row_dimensions[r].height = auto_height(row, widths, min_height=24, line_pt=12.2, max_height=70)
            r += 1
        r += 2
    ws.freeze_panes = "A4"
    page_setup(ws, "landscape")


def build_data_packs(wb):
    ws = wb.create_sheet("06 Test Data Packs")
    ws.sheet_view.showGridLines = False
    ws.sheet_properties.tabColor = TEAL
    headers = ["Pack ID", "Data pack", "Controlled description and purpose", "Used by (examples)"]
    widths = [10, 28, 105, 28]
    sheet_title(ws, "Test data packs", "Reusable synthetic data design. Never populate these packs with live trainee, Aadhaar, APAAR, financial or certificate data. All dates/rates/trade editions are dynamic and require a signed current rule card.", len(headers))
    table_header(ws, 4, headers, widths)
    ws.freeze_panes = "C5"
    for i, row in enumerate(content.DATA_PACKS, 5):
        for j, v in enumerate(row, 1):
            put(ws, i, j, v, border=True, size=9.5, bold=(j == 1), fill=PALE if i % 2 == 0 else None)
        ws.cell(i, 1).alignment = CENTER_ALIGN
        ws.row_dimensions[i].height = auto_height(row, widths, min_height=35, line_pt=12.0, max_height=100)
    page_setup(ws, "landscape", print_titles="1:4")


def build_permissions(wb):
    ws = wb.create_sheet("07 Permissions Matrix")
    ws.sheet_view.showGridLines = False
    ws.sheet_properties.tabColor = TEAL
    headers = ["Capability / action", "Required permission", "Principal may hold? (explicit grant)",
               "Administrator may hold?", "Student may hold?", "Expected result without required grant", "Key test cases"]
    widths = [45, 44, 21, 19, 19, 25, 35]
    sheet_title(ws, "Role and permission test matrix",
                "Role names identify authority; they do not grant permissions. '*' means grantable to that role but still requires an explicit membership grant. Principal-only actions cannot be held by an Administrator even if a grant row is injected. See PERMISSIONS.md.", len(headers))
    table_header(ws, 4, headers, widths)
    ws.freeze_panes = "B5"
    for i, row in enumerate(content.PERMISSION_MATRIX, 5):
        for j, v in enumerate(row, 1):
            put(ws, i, j, v, border=True, size=9.6, fill=PALE if i % 2 == 0 else None, bold=(j == 1))
        for j in (3, 4, 5, 6):
            ws.cell(i, j).alignment = CENTER_ALIGN
        ws.row_dimensions[i].height = auto_height(row, widths, min_height=25, line_pt=12.0, max_height=65)
    # Correct the Administrator student.accounts.manage row in place of any ambiguity in the source summary.
    for i in range(5, 5 + len(content.PERMISSION_MATRIX)):
        if ws.cell(i, 1).value == "Create student portal login for approved admission":
            ws.cell(i, 2).value = "student.accounts.manage"
            ws.cell(i, 3).value = "Yes, if granted"
            ws.cell(i, 4).value = "Yes*"
            ws.cell(i, 5).value = "No"
            ws.cell(i, 6).value = "DENY (both role types)"
    page_setup(ws, "landscape", print_titles="1:4")


def build_open_decisions(wb):
    ws = wb.create_sheet("08 Open Decisions")
    ws.sheet_view.showGridLines = False
    ws.sheet_properties.tabColor = GOLD
    headers = ["ID", "Open topic", "Current state / gap", "QA treatment until formally decided", "Controls", "Scenarios"]
    widths = [9, 30, 62, 68, 17, 18]
    sheet_title(ws, "Open decisions register — QA treatment",
                "OPEN means not approved for implementation by being listed. Do not invent a rule, placeholder official ID or pass criterion. Escalate through the Product Owner/Compliance decision process; update the pack after a documented decision.", len(headers))
    table_header(ws, 4, headers, widths)
    ws.freeze_panes = "C5"
    for i, row in enumerate(content.OPEN_ITEMS, 5):
        for j, v in enumerate(row, 1):
            put(ws, i, j, v, border=True, size=9.4, bold=(j == 1), fill=PALE if i % 2 == 0 else None)
        ws.cell(i, 1).alignment = CENTER_ALIGN
        ws.row_dimensions[i].height = auto_height(row, widths, min_height=35, line_pt=11.8, max_height=85)
    ws.auto_filter.ref = f"A4:F{4+len(content.OPEN_ITEMS)}"
    page_setup(ws, "landscape", print_titles="1:4")


def build_sources(wb):
    ws = wb.create_sheet("09 Sources")
    ws.sheet_view.showGridLines = False
    ws.sheet_properties.tabColor = TEAL
    headers = ["Source ID", "Class", "Publisher", "Title", "Date / version", "URL", "What it supports in this pack", "Caution / drift note"]
    widths = [10, 24, 28, 45, 23, 52, 55, 50]
    sheet_title(ws, "Regulatory and internal source register",
                "Reviewed 22-Dec-2026 (Asia/Kolkata). Official pages/circulars are dynamic; URLs are retained for verification. Internal baseline documents are controlled project sources, not law. No Government endorsement is implied.", len(headers))
    table_header(ws, 4, headers, widths)
    ws.freeze_panes = "D5"
    r = 5
    for s in content.SOURCES:
        vals = [s["id"], s["class"], s["publisher"], s["title"], s["date"], s["url"], s["use"], s["caution"]]
        for j, v in enumerate(vals, 1):
            cell = put(ws, r, j, v, border=True, size=9.1 if j in (3, 6, 7, 8) else 9.4,
                       bold=(j == 1), fill=PALE if r % 2 == 0 else None)
        url_cell = ws.cell(r, 6)
        if str(s["url"]).startswith("http"):
            url_cell.hyperlink = s["url"]
            url_cell.font = font(size=9.1, color="1D4ED8")
        ws.row_dimensions[r].height = auto_height([vals[2], vals[3], vals[5], vals[6], vals[7]], [28, 45, 52, 55, 50], min_height=40, line_pt=11.6, max_height=120)
        r += 1
    r += 1
    merge_text(ws, r, 1, 8, "Internal controlled baseline (not an external regulatory source)", bold=True, color=WHITE, size=11,
               fill=SLATE, height=23, align=Alignment(vertical="center"))
    r += 1
    for s in content.INTERNAL_SOURCES:
        put(ws, r, 1, s["id"], border=True, bold=True, fill=PALE)
        ws.merge_cells(start_row=r, start_column=2, end_row=r, end_column=8)
        put(ws, r, 2, s["title"], border=True)
        for c in range(2, 9):
            ws.cell(r, c).border = BORDER
        ws.row_dimensions[r].height = 22
        r += 1
    ws.auto_filter.ref = f"A4:H{4+len(content.SOURCES)}"
    page_setup(ws, "landscape", print_titles="1:4")


def build_defect_log(wb):
    ws = wb.create_sheet("10 Defect Log")
    ws.sheet_view.showGridLines = False
    ws.sheet_properties.tabColor = GOLD
    headers = ["Defect ID", "Date found", "Build / commit", "Module", "Linked case(s)", "Defect title",
               "Reproduction steps", "Expected result", "Actual result", "Severity", "Priority", "Regulatory / financial impact",
               "Owner", "Status", "Fixed in build", "Retest result", "Evidence ref", "Closure approver"]
    widths = [12, 13, 16, 24, 20, 38, 55, 43, 43, 10, 10, 36, 16, 18, 14, 30, 28, 18]
    sheet_title(ws, "Defect log — execution template",
                "Empty by design: the QA pack is a design baseline, not evidence of findings. Log every Fail/Blocked case issue here. Do not paste full Aadhaar/tokens/PII into defect text or attachments.", len(headers))
    table_header(ws, 4, headers, widths)
    ws.freeze_panes = "F5"
    for r in range(5, 65):
        for c in range(1, len(headers) + 1):
            put(ws, r, c, None, border=True, fill=PALE if r % 2 == 0 else None, size=9.3)
        ws.row_dimensions[r].height = 28
    add_list_validation(ws, "J5:J64", ["S1", "S2", "S3", "S4"], "Severity")
    add_list_validation(ws, "K5:K64", ["P1", "P2", "P3"], "Priority")
    add_list_validation(ws, "N5:N64", ["New", "Triaged", "In Progress", "Fixed", "Ready for Retest", "Retest Passed", "Closed", "Rejected", "Deferred"], "Defect status")
    add_list_validation(ws, "P5:P64", ["Not retested", "Pass", "Fail", "Blocked"], "Retest result")
    for val, fill, fnt in [("S1", RED_LIGHT, font(color=RED, bold=True)), ("S2", AMBER_LIGHT, font(color=AMBER, bold=True))]:
        ws.conditional_formatting.add("J5:J64", CellIsRule(operator="equal", formula=[f'"{val}"'], fill=rgb(fill), font=fnt))
    ws.auto_filter.ref = "A4:R64"
    page_setup(ws, "landscape", print_titles="1:4")


def build_signoff(wb, first_case_row, last_case_row):
    ws = wb.create_sheet("11 Sign-off")
    ws.sheet_view.showGridLines = False
    ws.sheet_properties.tabColor = NAVY
    for col, w in {"A": 40, "B": 24, "C": 24, "D": 24, "E": 24, "F": 24}.items():
        ws.column_dimensions[col].width = w
    sheet_title(ws, "Test cycle sign-off", "Complete only after all exit criteria are evidenced. Statuses below are auto-linked to '03 Test Cases'. A blank or conditional approval is not release authorisation.", 6)
    merge_text(ws, 4, 1, 6, "CYCLE IDENTITY (complete before execution)", bold=True, color=TEAL, size=11, fill=PALE_TEAL, height=23, align=Alignment(vertical="center"))
    fields = [("Release / build version", ""), ("Source commit SHA", ""), ("Environment / base URL", ""),
              ("Database snapshot / seed version", ""), ("Rule-card register version/date", ""), ("Test cycle ID and dates", ""),
              ("Lead tester", ""), ("Compliance reviewer", "")]
    r = 5
    for label, val in fields:
        put(ws, r, 1, label, bold=True, border=True, fill=PALE)
        ws.merge_cells(start_row=r, start_column=2, end_row=r, end_column=6)
        put(ws, r, 2, val, border=True, fill="FFFDF5")
        for c in range(2, 7):
            ws.cell(r, c).border = BORDER
        ws.row_dimensions[r].height = 24
        r += 1
    r += 1
    merge_text(ws, r, 1, 6, "EXECUTION SUMMARY (auto-calculated)", bold=True, color=TEAL, size=11, fill=PALE_TEAL, height=23, align=Alignment(vertical="center"))
    r += 1
    for j, h in enumerate(["Metric", "Cases", "% of suite"], 1):
        put(ws, r, j, h, bold=True, color=WHITE, fill=TEAL, border=True)
    r += 1
    tc = "'03 Test Cases'"
    for st in ["Not Run", "In Progress", "Pass", "Fail", "Blocked", "Deferred", "Not Applicable"]:
        put(ws, r, 1, st, border=True, fill=PALE)
        put(ws, r, 2, f'=COUNTIF({tc}!$N${first_case_row}:$N${last_case_row},A{r})', border=True)
        put(ws, r, 3, f'=IF($B${r+1}=0,0,B{r}/$B${r+1})', border=True).number_format = "0%"
        r += 1
    put(ws, r, 1, "Total cases", bold=True, border=True, fill=PALE_TEAL)
    put(ws, r, 2, f"=SUM(B{r-7}:B{r-1})", bold=True, border=True, fill=PALE_TEAL)
    put(ws, r, 3, "=IF(B{0}=0,0,SUM(C{1}:C{0}))".format(r, r - 7), bold=True, border=True, fill=PALE_TEAL).number_format = "0%"
    r += 2

    # Fix the % of suite denominator to total row by referencing it explicitly in formulas above via simple overwrite.
    total_row = r - 2
    status_start = total_row - 7
    for i in range(status_start, total_row):
        ws.cell(i, 3).value = f"=IF($B${total_row}=0,0,B{i}/$B${total_row})"
    ws.cell(total_row, 3).value = f"=IF(B{total_row}=0,0,SUM(C{status_start}:C{total_row-1}))"

    merge_text(ws, r, 1, 6, "QUALITY GATES (set each to Met / Not Met / N/A and keep evidence)", bold=True, color=TEAL, size=11, fill=PALE_TEAL, height=23, align=Alignment(vertical="center"))
    r += 1
    put(ws, r, 1, "Gate / exit criterion", bold=True, color=WHITE, fill=TEAL, border=True)
    put(ws, r, 2, "Met?", bold=True, color=WHITE, fill=TEAL, border=True)
    ws.merge_cells(start_row=r, start_column=3, end_row=r, end_column=6)
    put(ws, r, 3, "Evidence / rationale", bold=True, color=WHITE, fill=TEAL, border=True)
    gate_header = r
    r += 1
    gates = [
        "100% of P0 cases executed; 100% Pass (or documented N/A approved by QA Lead)",
        "No open S1 or S2 defect; other open defects risk-accepted with owner and target",
        "All 33 controls have executed evidence or an approved, owned exception",
        "Signed current regulatory rule cards cover every dynamic value used",
        "Security/privacy checks for tenant isolation, Aadhaar, role ceiling and no secret leakage passed",
        "Financial ledger/receipt/drawer reconciliation has zero unexplained difference",
        "Upgrade, backup/restore and outbox recovery rehearsed on the release candidate",
        "UAT stakeholders have signed the agreed scope; residual risks and open decisions are recorded",
    ]
    for g in gates:
        put(ws, r, 1, g, border=True, fill=PALE, size=9.7)
        put(ws, r, 2, "", border=True, fill="FFFDF5")
        ws.merge_cells(start_row=r, start_column=3, end_row=r, end_column=6)
        put(ws, r, 3, "", border=True, fill="FFFDF5")
        for c in range(3, 7):
            ws.cell(r, c).border = BORDER
        ws.row_dimensions[r].height = 34
        r += 1
    add_list_validation(ws, f"B{gate_header+1}:B{r-1}", ["Not Met", "Met", "N/A"], "Quality gate")
    r += 1

    merge_text(ws, r, 1, 6, "FORMAL DECISION AND SIGN-OFF", bold=True, color=TEAL, size=11, fill=PALE_TEAL, height=23, align=Alignment(vertical="center"))
    r += 1
    for j, h in enumerate(["Role", "Name", "Decision", "Signature (typed name)", "Date", "Comments / conditions"], 1):
        put(ws, r, j, h, bold=True, color=WHITE, fill=NAVY, border=True, align=CENTER_ALIGN)
    header_row = r
    r += 1
    roles = ["QA Lead", "Compliance / Regulatory Owner", "Product Owner / Business Owner",
             "Security / Privacy Reviewer", "Engineering / Release Manager", "UAT Representative (Principal/Admin)"]
    for role in roles:
        put(ws, r, 1, role, bold=True, border=True, fill=PALE)
        for c in range(2, 7):
            put(ws, r, c, "", border=True, fill="FFFDF5")
        ws.row_dimensions[r].height = 36
        r += 1
    add_list_validation(ws, f"C{header_row+1}:C{r-1}", ["", "Approved", "Approved with conditions", "Rejected", "Abstained"], "Decision")
    r += 1
    merge_text(ws, r, 1, 6,
               "Conditions / residual-risk statement (required for conditioned approval):", bold=True, color=AMBER, fill=AMBER_LIGHT, height=24,
               align=Alignment(vertical="center"))
    r += 1
    ws.merge_cells(start_row=r, start_column=1, end_row=r+3, end_column=6)
    put(ws, r, 1, "", border=True, fill="FFFDF5")
    for rr in range(r, r + 4):
        for cc in range(1, 7):
            ws.cell(rr, cc).border = BORDER
    r += 5
    merge_text(ws, r, 1, 6,
               "QA sign-off confirms evidence against the recorded baseline and rule cards only; it does not itself certify statutory compliance or authorise production deployment.",
               color=SLATE, size=9, italic=True, height=25)
    page_setup(ws, "portrait")


def build_cycles(wb):
    ws = wb.create_sheet("12 Execution Cycles")
    ws.sheet_view.showGridLines = False
    ws.sheet_properties.tabColor = SLATE
    headers = ["Cycle ID", "Build / commit", "Environment", "Planned start", "Planned end", "Scope / case range",
               "Lead tester", "Cases executed", "Pass", "Fail", "Blocked", "Exit status", "Evidence location", "Notes"]
    widths = [12, 18, 20, 14, 14, 32, 18, 12, 10, 10, 10, 18, 36, 36]
    sheet_title(ws, "Execution cycle log",
                "Use one row per formal cycle (e.g. smoke, functional cycle 1, regression, UAT, operational rehearsal). All counts must reference the recorded build and evidence location.", len(headers))
    table_header(ws, 4, headers, widths)
    ws.freeze_panes = "C5"
    sample = [
        ("CYC-00", "Design baseline", "N/A", "22-Dec-2026", "22-Dec-2026", "Pack authoring only — no execution", "", "", "", "", "", "Baseline issued", "", "212 cases designed; all Not Run"),
        ("CYC-01", "", "", "", "", "Smoke / P0 critical subset", "", "", "", "", "", "", "", ""),
        ("CYC-02", "", "", "", "", "Functional cycle 1 — full suite", "", "", "", "", "", "", "", ""),
        ("CYC-03", "", "", "", "", "Functional cycle 2 / retest", "", "", "", "", "", "", "", ""),
        ("CYC-04", "", "", "", "", "Integration, security, concurrency & NFR", "", "", "", "", "", "", "", ""),
        ("CYC-05", "", "", "", "", "Regression, upgrade, recovery & UAT", "", "", "", "", "", "", "", ""),
    ]
    for i, row in enumerate(sample, 5):
        for j, v in enumerate(row, 1):
            put(ws, i, j, v, border=True, size=9.5, fill=(PALE_TEAL if i == 5 else "FFFDF5" if i > 5 else PALE))
        ws.row_dimensions[i].height = 30
    add_list_validation(ws, "L5:L30", ["", "Planned", "In Progress", "Exit criteria met", "Exit criteria not met", "On hold", "Baseline issued"], "Cycle exit status")
    page_setup(ws, "landscape", print_titles="1:4")


def write_csv():
    columns = ["Case ID", "Module", "Title", "Objective", "Type", "Priority", "Role / Actor",
               "Preconditions & Test Data", "Test Steps", "Expected Result", "Regulatory Controls",
               "E2E Scenarios", "Automation", "Execution Status"]
    with CSV_PATH.open("w", encoding="utf-8-sig", newline="") as fh:
        writer = csv.writer(fh)
        writer.writerow(columns)
        for c in CASES:
            writer.writerow([c["id"], c["module"], c["title"], c["objective"], c["type"], c["priority"], c["role"],
                             c["data"], c["steps"], c["expected"], "; ".join(c["rc"]), "; ".join(c["e2e"]),
                             c["automation"], "Not Run"])


def main():
    # Structural assertions before generating deliverables.
    ids = [c["id"] for c in CASES]
    assert len(ids) == len(set(ids)), "Duplicate test-case IDs"
    rc_ids = {r[0] for r in content.CONTROLS}
    e2e_ids = {e[0] for e in content.E2E}
    for c in CASES:
        assert all(r in rc_ids for r in c["rc"]), c["id"]
        assert all(e in e2e_ids for e in c["e2e"]), c["id"]
    assert rc_ids == {r for c in CASES for r in c["rc"]}, "Uncovered control"
    assert e2e_ids == {e for c in CASES for e in c["e2e"]}, "Uncovered E2E scenario"

    wb = Workbook()
    data = {"cases": CASES}
    build_readme(wb, data)
    build_dashboard(wb)
    build_scenarios(wb)
    first, last = build_cases(wb)
    build_traceability(wb, first, last)
    build_decision_tables(wb)
    build_data_packs(wb)
    build_permissions(wb)
    build_open_decisions(wb)
    build_sources(wb)
    build_defect_log(wb)
    build_signoff(wb, first, last)
    build_cycles(wb)
    wb.properties.title = "ITI ERP — Detailed Test Case Pack v1.0"
    wb.properties.subject = "Regulatory-aligned end-to-end QA test cases for Bihar private ITI ERP (CTS)"
    wb.properties.creator = "Senior QA Lead — ITI ERP QA"
    wb.properties.keywords = "ITI, ERP, DGT, MSDE, NCVT, SIDH, CTS, QA, test cases"
    wb.properties.description = "Controlled QA design baseline dated 22 December 2026. Not an execution record or Government publication."
    wb.calculation.fullCalcOnLoad = True
    wb.save(XLSX_PATH)
    write_csv()
    print(f"Wrote {XLSX_PATH} ({XLSX_PATH.stat().st_size:,} bytes)")
    print(f"Wrote {CSV_PATH} ({CSV_PATH.stat().st_size:,} bytes)")
    print(f"Cases: {len(CASES)}; E2E: {len(content.E2E)}; controls: {len(content.CONTROLS)}")


if __name__ == "__main__":
    main()
