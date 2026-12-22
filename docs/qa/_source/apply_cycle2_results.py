"""Apply Cycle 2 probe evidence to the cumulative execution record and gap matrix.

Inputs (never modified):
  ITI_ERP_QA_v1.0/ITI_ERP_Execution_Record_Cycle1_2026-12-22.xlsx
  ITI_ERP_QA_v1.0/execution_evidence/cycle2_*_run*.json (the nine files of EVIDENCE_FILES)
  ITI_ERP_QA_v1.0/execution_evidence/Cycle1_Remaining_Scope_and_Control_Gaps.json

Outputs:
  ITI_ERP_QA_v1.0/ITI_ERP_Execution_Record_Cycle2_2026-12-23.xlsx
  ITI_ERP_QA_v1.0/Cycle2_Case_Outcomes_2026-12-23.csv
  ITI_ERP_QA_v1.0/execution_evidence/remaining-scope-and-control-gaps.json

Only cases asserted Pass in a complete Cycle 2 evidence file are marked Pass.
Every other case stays Not Run. Counts and control states are worked out from the
evidence; Cycle 2 defects are listed in DEFECTS.
"""
from __future__ import annotations

import csv
import json
from collections import Counter, defaultdict
from pathlib import Path

import openpyxl
from openpyxl.styles import Alignment

WORKSPACE = Path(__file__).resolve().parents[3]
OUT = WORKSPACE / "ITI_ERP_QA_v1.0"
EV = OUT / "execution_evidence"

SRC = OUT / "ITI_ERP_Execution_Record_Cycle1_2026-12-22.xlsx"
DST = OUT / "ITI_ERP_Execution_Record_Cycle2_2026-12-23.xlsx"
CSV_OUT = OUT / "Cycle2_Case_Outcomes_2026-12-23.csv"
GAP_ARCHIVE = EV / "Cycle1_Remaining_Scope_and_Control_Gaps.json"
GAP_OUT = EV / "remaining-scope-and-control-gaps.json"

DAY = "2026-12-23"
EXECUTOR = "QA Cycle 2 (automated)"
CANDIDATE = (
    "Groups acad_adm, core, exam, fees, student_ops: b362565 + the fixes later committed in c60289e; "
    "UX groups: c60289e + the screen fixes committed in 482c9a7; ux_browsers and ux_performance also with the numbering fix committed in df837e4"
)
FIXED_IN = {"UX-001": "482c9a7", "UX-003": "482c9a7", "UX-006": "df837e4"}
EVIDENCE_FILES = [
    "cycle2_acad_adm_run2.json",
    "cycle2_core_run1.json",
    "cycle2_exam_run1.json",
    "cycle2_fees_run1.json",
    "cycle2_student_ops_run1.json",
    "cycle2_ux_keyboard_run1.json",
    "cycle2_ux_reflow_run1.json",
    "cycle2_ux_browsers_run1.json",
    "cycle2_ux_performance_run1.json",
]
SCOPE = 74
DECIDED = (
    "The browser matrix and the performance limits were decided by Claude under the user's delegation, "
    "23-Dec-2026 IST, before the measurements; they are not a signed Product Owner approval."
)
BEFORE = {
    "UX-001": "cycle2_ux_keyboard_before.json (32/43) -> cycle2_ux_keyboard_run1.json",
    "UX-003": "cycle2_ux_reflow_before.json (98/115) -> cycle2_ux_reflow_run1.json",
    "UX-006": "cycle2_ux_performance_before.json (11/13) -> cycle2_ux_performance_run1.json",
}
# id, case, title, steps, expected, actual before and after, severity, priority, impact
DEFECTS = [
    ('QA-C2-001', 'UX-001', 'No skip link: the keyboard had to pass the whole side menu on every page', 'Sign in; press Tab on any workspace page.', 'The first Tab stop offers a way past the menu.', "Before: first Tab stop was the menu. After: first Tab stop is a visible 'Skip to main content' link and Enter moves the focus into the page.", 'S4', 'P3', 'Accessibility only; no data, regulatory or financial impact.'),
    ('QA-C2-002', 'UX-001', "Keyboard focus was lost after 'Close without saving' on a long form", "Open New admission with the keyboard, type, press Escape, choose 'Close without saving'.", 'Focus returns to the button that opened the form.', "Before: focus on BODY. After: focus on 'New admission'.", 'S3', 'P2', 'A keyboard user starts again from the top of the page; no data impact.'),
    ('QA-C2-003', 'UX-001', 'Keyboard focus was lost when a form opened from a list row was cancelled or saved', 'From a list row open Review or Record payment with the keyboard; cancel or save it.', "Focus returns to the row's button (or to the page content when the row has left the list).", 'Before: focus on BODY because the list is loaded again and its buttons are replaced. After: focus on the same place in the same row, also when the server is slow.', 'S3', 'P2', 'Affects approval and payment by keyboard; no data impact.'),
    ('QA-C2-004', 'UX-001', 'Keyboard focus was lost when the server refused a save', 'Save an admission with a mobile number that is already used.', 'Focus goes to the error message.', 'Before: focus on BODY because the busy save button is switched off. After: the message in the form has the focus and is in view.', 'S3', 'P2', 'The refusal itself was always correct; no data impact.'),
    ('QA-C2-005', 'UX-001', 'A focused control could stand hidden under the fixed top bar', 'Go back through a long page with Shift+Tab.', 'The focused control is in view.', "Before: 'Refresh' was under the top bar. After: the page scrolls so that the control stands below the bar.", 'S4', 'P3', 'Accessibility only.'),
    ('QA-C2-006', 'UX-003', 'Exam form: the marks fields overlapped each other on tablet and desktop widths', 'Open Record exam attempt at 768 px or wider.', 'Maximum marks, Marks obtained and Result are completely visible.', 'Before: the right part of each marks field was covered by the next field. After: every field keeps to its own column and the paper names have more room.', 'S3', 'P2', 'Marks were stored correctly; risk of misreading while typing.'),
    ('QA-C2-007', 'UX-003', 'Registers: the fixed Actions column covered most of the table on phones and tablets', 'Open the admission, enrollment, fee-account, receipt or batch register at 320, 400 or 768 px and scroll the table sideways.', 'Every column can be read.', 'Before: only a strip of 50-110 px was left beside Actions, so names and numbers could not be read. After: below 992 px Actions scrolls with the other columns.', 'S3', 'P2', 'Wrong-row risk on small screens; no data impact.'),
    ('QA-C2-008', 'UX-003', 'Admission form: a long button made the form wider than a phone screen', 'Open New admission at 320 or 400 px and save it empty.', 'No text is cut off.', "Before: 'Add higher qualification (optional)' and the error summary were cut at the right edge. After: the button text wraps and the form fits.", 'S4', 'P3', 'Layout only.'),
    ('QA-C2-009', 'UX-001', 'A searched list could show all records although the search box still held the search text', 'Search a register, open a form from the row and close it (or type a search while the list is still loading) on a slow connection.', 'The list shows only the records that match the search box, whichever answer arrives first.', "Before: with the whole-list answer arriving last, 6 fee accounts were shown under the search 'Payment Ready Trainee' and the focus was lost. After: only the searched trainee, focus back on the row's button, in both answer orders.", 'S3', 'P2', 'A clerk could act on the wrong trainee row.'),
    ('QA-C2-010', 'UX-001', 'Payment form: posting before the charges had loaded showed a false error', "On a slow connection open Record payment, enter an amount below the balance and press 'Post payment' before the split appears.", 'The payment is posted once the charges are known; no wrong message.', "Before: 'The amount is more than the outstanding charges' although the balance was higher, and the message stayed after the charges had loaded. After: saving waits for the charges and the payment is posted once.", 'S3', 'P2', 'A correct payment was refused with a wrong reason; no money was recorded wrongly.'),
    ('QA-C2-011', 'UX-006', 'Payments, results and approvals sometimes failed with a server error while an admission was being saved', '20 users work for 15 minutes with reads and writes (cycle2_ux_run.ps1 -Case performance).', 'No API 5xx and no database deadlock.', "Before: 9 of 8,254 requests answered 500, each from a deadlock (9 deadlocks); nothing was saved wrongly. In a writes-only stress test 189 deadlocks in 37 seconds. After: 0 deadlocks in the same stress test and in the repeated 15-minute load. Cause: finding the next number locked every record of the institute.", 'S2', 'P1', 'The user had to save again; no money, number or seat was wrong.'),
]


def log_defects(wb):
    ws = wb["10 Defect Log"]
    first = next(r for r in range(5, ws.max_row + 1) if not ws.cell(r, 1).value)
    for r, (did, case, title, steps, expected, actual, severity, priority, impact) in enumerate(DEFECTS, first):
        values = [did, DAY, "c60289e", "Usability, accessibility & NFR", case, title, steps, expected,
                  actual, severity, priority, impact, "Engineering", "Closed on QA evidence", FIXED_IN[case], "Pass", BEFORE[case],
                  "QA retest passed; human QA/Product closure acknowledgement pending"]
        for c, value in enumerate(values, 1):
            ws.cell(r, c).value = value
            ws.cell(r, c).alignment = Alignment(vertical="top", wrap_text=True)


def load_evidence():
    covered = {}
    groups = []
    total_checks = total_passed = total_failed = 0
    for name in EVIDENCE_FILES:
        path = EV / name
        data = json.loads(path.read_text(encoding="utf-8"))
        summary = data["summary"]
        assert summary["failed"] == 0, f"{name} has failed checks"
        assert summary["passed"] == summary["total"], f"{name} summary mismatch"
        total_checks += summary["total"]
        total_passed += summary["passed"]
        total_failed += summary["failed"]
        passed_cases = []
        for case_id, case in data.get("cases", {}).items():
            if case.get("pass") is True:
                passed_cases.append(case_id)
                assert case_id not in covered, f"{case_id} duplicated across evidence files"
                covered[case_id] = {
                    "file": name,
                    "group": data.get("group"),
                    "database": data.get("database"),
                    "generatedAt": data.get("generatedAt"),
                    "checks": case.get("checks", 0),
                    "names": case.get("names", []),
                }
        assert len(passed_cases) == len(data.get("cases", {})), f"{name} has a failed case"
        groups.append({
            "file": name,
            "group": data.get("group"),
            "database": data.get("database"),
            "generatedAt": data.get("generatedAt"),
            "checks": summary["total"],
            "passed": summary["passed"],
            "failed": summary["failed"],
            "cases": len(passed_cases),
        })
    return covered, groups, total_checks, total_passed, total_failed


def update_workbook(covered, groups, met, partial):
    wb = openpyxl.load_workbook(SRC)
    ws = wb["03 Test Cases"]
    headers = {ws.cell(4, c).value: c for c in range(1, ws.max_column + 1)}
    col = {key: headers[key] for key in (
        "Case ID", "Execution Status", "Actual Result / Evidence Ref", "Defect ID",
        "Executed By", "Executed On", "Notes / Blockers",
    )}
    found = set()
    remaining_seen = set()
    for r in range(5, ws.max_row + 1):
        case_id = ws.cell(r, col["Case ID"]).value
        if case_id in covered:
            item = covered[case_id]
            actual = " | ".join(item["names"]) if item["names"] else "All checks passed"
            ws.cell(r, col["Execution Status"]).value = "Pass"
            ws.cell(r, col["Actual Result / Evidence Ref"]).value = actual
            ws.cell(r, col["Defect ID"]).value = None
            ws.cell(r, col["Executed By"]).value = EXECUTOR
            ws.cell(r, col["Executed On"]).value = DAY
            ws.cell(r, col["Notes / Blockers"]).value = (
                f"Evidence: {item['file']} ({item['checks']}/{item['checks']} checks; "
                f"group={item['group']}; DB={item['database']}; generatedAt={item['generatedAt']})"
            )
            found.add(case_id)
        elif ws.cell(r, col["Execution Status"]).value == "Not Run":
            remaining_seen.add(case_id)
            ws.cell(r, col["Notes / Blockers"]).value = (
                "Remaining after Cycle 2: browser/accessibility/performance matrix not executed."
            )
    assert found == set(covered), sorted(set(covered) - found)
    assert len(covered) + len(remaining_seen) == SCOPE
    done, left = len(covered), len(remaining_seen)
    passed, checks = 212 - left, sum(g["checks"] for g in groups)
    controls = f"{met}/33 controls Met, {len(partial)} Partial"
    log_defects(wb)

    readme = wb["00 Read Me"]
    readme["A2"] = (
        "Execution record - cumulative Cycle 1 + Cycle 2 (23 December 2026) - "
        "QA statuses only; NOT a production approval"
    )

    cy = wb["12 Execution Cycles"]
    row = 7  # CYC-02
    cycle = {
        1: "CYC-02",
        2: CANDIDATE,
        3: "Isolated local QA clones " + ", ".join(g["database"] for g in groups),
        4: "2026-12-22",
        5: DAY,
        6: f"Cycle 2 - remaining {SCOPE} P1/P2 cases: {done} executed, {left} Not Run",
        7: EXECUTOR,
        8: done,
        9: done,
        10: 0,
        11: 0,
        12: f"{done}/{SCOPE} remaining Pass; overall {passed}/212 Pass, 0 Fail, {left} Not Run; {controls}; PRODUCTION NOT APPROVED",
        13: "ITI_ERP_QA_v1.0/execution_evidence/cycle2_*.json; Cycle2_Execution_Report_2026-12-23.md",
        14: (
            f"Group checks {checks}/{checks}: "
            + ", ".join(f"{g['group']} {g['passed']}/{g['checks']} ({g['cases']} cases)" for g in groups)
            + f". {len(DEFECTS)} Cycle 2 product defects ({DEFECTS[0][0]}..{DEFECTS[-1][0]}), all fixed and retested. {DECIDED}"
        ),
    }
    for c, value in cycle.items():
        cy.cell(row, c).value = value
        cy.cell(row, c).alignment = Alignment(vertical="top", wrap_text=True)
    cy.row_dimensions[row].height = 90

    # The cumulative workbook keeps the Cycle 1 sign-off pages only in the
    # preserved Cycle 1 workbook. This copy shows the Cycle 2 position:
    # evidence complete for the executed scope, no Cycle 2 / production sign-off.
    so = wb["11 Sign-off"]
    identity = {
        5: "QA Cycle 2 on b362565, c60289e, 482c9a7 and the numbering fix; PHP 8.3.33; MariaDB 10.4.32",
        6: CANDIDATE,
        7: "Isolated local QA clones " + ", ".join(g["database"] for g in groups) + "; synthetic only",
        8: ".qa_work/base-z.sql disposable clone reset per group (iti_erp_test_qa2212z*); synthetic only",
        10: "Cycle 2 - remaining 74 P1/P2 cases, 22-23 Dec 2026",
        11: "QA Cycle 2 (automated)",
        12: "No Cycle 2 approval recorded. Cycle 1 user-supplied conditional approvals (22-Dec-2026) are preserved in the Cycle 1 packet/workbook and cover Cycle 1 closure only; production deployment remains NOT APPROVED.",
    }
    for row, value in identity.items():
        so.cell(row, 2).value = value
    gates = {
        27: ("Met", "All 115 P0 cases Pass (Cycle 1 evidence); unaffected by Cycle 2 P1/P2 scope."),
        28: ("Met", f"No open S1/S2 defect; QA-C1-001..004 and {DEFECTS[0][0]}..{DEFECTS[-1][0]} fixed and retested."),
        29: ("Not Met" if partial else "Met", controls + (f": {', '.join(partial)}" if partial else "") + f" on linked executed cases. {DECIDED}"),
        30: ("Met", "RCARD-01..05 approved by Compliance & Product Owner 22-Dec-2026; unchanged in Cycle 2."),
        31: ("Met", "Security/privacy checks Pass; Cycle 2 security cases 3/3 Pass on isolated QA clones."),
        32: ("Met", "Fee cases Pass including all 11 remaining fee cases (92/92 checks) on synthetic data."),
        33: ("Met", "Cycle 1 disposable operational rehearsal 15/15 technical checks; Cycle 2 ops cases Pass; production rehearsal still required before production decision."),
        34: ("Not Met", "No Cycle 2/production sign-off; Cycle 1 conditional acceptance is historical."),
    }
    for row, (decision, evidence) in gates.items():
        so.cell(row, 2).value = decision
        so.cell(row, 3).value = evidence
    for row in range(38, 44):
        so.cell(row, 2).value = ""
        so.cell(row, 3).value = "Pending - no Cycle 2 approval"
        so.cell(row, 4).value = ""
        so.cell(row, 5).value = ""
        if row == 38:
            so.cell(row, 6).value = "Cycle 2 has no production sign-off; see Cycle1 packet for historical Cycle 1 conditional approvals."
        elif row == 39:
            so.cell(row, 6).value = "Rule cards remain approved from 22-Dec-2026; no new regulatory approval sought for Cycle 2."
        elif row == 40:
            so.cell(row, 6).value = "No Cycle 2 product-owner approval recorded."
        elif row in (41, 42, 43):
            so.cell(row, 6).value = "Pending for Cycle 2 / production decision."
    so["A46"] = (
        "No Cycle 2 residual-risk acceptance or production approval is recorded here. "
        "The Cycle 1 user-supplied conditional acceptance dated 22-Dec-2026 is preserved in "
        "Cycle1_Signoff_and_Residual_Risk_Packet.md and the Cycle 1 workbook; it covers Cycle 1 "
        "closure only and does not approve production. Still open: production operational rehearsal, "
        "master pre-check, human sign-offs and the separate production decision. " + DECIDED
    )

    wb.properties.title = "ITI ERP - QA Cycle 2 Cumulative Execution Record (2026-12-23)"
    wb.properties.description = (
        f"Cumulative execution record: Cycle 1 138 Pass / 74 Not Run plus Cycle 2 {done} Pass / {left} Not Run. "
        f"Overall {passed}/212 Pass, 0 Fail, {left} Not Run; {controls}. "
        f"Cycle 2 checks {checks}/{checks} on isolated synthetic QA clones. PRODUCTION NOT APPROVED."
    )
    assert wb["03 Test Cases"].max_row == 216
    wb.save(DST)

    status_counts = Counter()
    by_priority = defaultdict(Counter)
    for r in range(5, ws.max_row + 1):
        status = ws.cell(r, col["Execution Status"]).value
        priority = ws.cell(r, headers["Priority"]).value
        status_counts[status] += 1
        by_priority[priority][status] += 1
    return status_counts, by_priority


def write_outcomes_csv():
    wb = openpyxl.load_workbook(DST, data_only=True)
    ws = wb["03 Test Cases"]
    headers = {ws.cell(4, c).value: c for c in range(1, ws.max_column + 1)}
    rows_by_id = {}
    for r in range(5, ws.max_row + 1):
        cid = ws.cell(r, headers["Case ID"]).value
        rows_by_id[cid] = {
            "case_id": cid,
            "module": ws.cell(r, headers["Module"]).value,
            "title": ws.cell(r, headers["Title"]).value,
            "priority": ws.cell(r, headers["Priority"]).value,
            "status": ws.cell(r, headers["Execution Status"]).value,
            "actual": ws.cell(r, headers["Actual Result / Evidence Ref"]).value or "",
            "notes": ws.cell(r, headers["Notes / Blockers"]).value or "",
        }
    archive = json.loads(GAP_ARCHIVE.read_text(encoding="utf-8"))
    scope_ids = [r["id"] for r in archive["cases"]]
    assert len(scope_ids) == SCOPE
    with CSV_OUT.open("w", encoding="utf-8", newline="") as handle:
        writer = csv.writer(handle)
        writer.writerow(["Case ID", "Module", "Title", "Priority", "Status",
                         "Actual Result / Evidence", "Notes / Blockers"])
        for cid in scope_ids:
            row = rows_by_id[cid]
            writer.writerow([row["case_id"], row["module"], row["title"], row["priority"],
                             row["status"], row["actual"], row["notes"]])


def write_gap_matrix(covered, groups, total_checks, total_passed, total_failed):
    archive = json.loads(GAP_ARCHIVE.read_text(encoding="utf-8"))
    remaining = [row for row in archive["cases"] if row["id"] not in covered]
    assert len(remaining) == SCOPE - len(covered)

    by_module = {}
    for row in remaining:
        entry = by_module.setdefault(row["module"], {
            "count": 0, "priorities": Counter(), "cases": [],
        })
        entry["count"] += 1
        entry["priorities"][row["priority"]] += 1
        entry["cases"].append(row)
    by_module = {
        module: {
            "count": entry["count"],
            "priorities": dict(entry["priorities"]),
            "cases": entry["cases"],
        }
        for module, entry in by_module.items()
    }

    controls = []
    for control in archive["controls"]:
        old_not_run = list(control.get("notRun", []))
        new_not_run = [cid for cid in old_not_run if cid not in covered]
        passed_now = len(old_not_run) - len(new_not_run)
        old_pass = int(control.get("statusCounts", {}).get("Pass", 0))
        status_counts = {"Pass": old_pass + passed_now}
        if new_not_run:
            status_counts["Not Run"] = len(new_not_run)
        updated = dict(control)
        updated["statusCounts"] = status_counts
        updated["notRun"] = new_not_run
        updated["coverage"] = "Partial" if new_not_run else "Met"
        assert status_counts["Pass"] + len(new_not_run) == control["linkedCases"]
        controls.append(updated)

    fully_met = [c["control"] for c in controls if c["coverage"] == "Met"]
    partial = [c["control"] for c in controls if c["coverage"] == "Partial"]
    assert len(controls) == 33 and len(fully_met) + len(partial) == 33

    cycle2 = {
        "date": DAY,
        "evidenceFiles": EVIDENCE_FILES,
        "groups": groups,
        "checks": {"total": total_checks, "passed": total_passed, "failed": total_failed},
        "casesExecuted": len(covered),
        "casesPassed": len(covered),
        "casesFailed": 0,
        "byPriority": dict(Counter(
            next(r["priority"] for r in archive["cases"] if r["id"] == cid) for cid in covered
        )),
        "coveredCases": sorted(covered),
        "defects": [{"id": d[0], "case": d[1], "title": d[2], "severity": d[6], "status": "Fixed and retested", "fixedIn": FIXED_IN[d[1]]} for d in DEFECTS],
        "delegatedDecision": DECIDED,
    }
    baseline = {
        "totalRemaining": archive["totalRemaining"],
        "byPriority": archive["byPriority"],
        "controlsSummary": archive["controlsSummary"],
        "controlsFullyCovered": archive["controlsFullyCovered"],
    }
    updated = {
        "asOf": DAY,
        "cycle1Baseline": baseline,
        "cycle2Results": cycle2,
        "totalRemaining": len(remaining),
        "byPriority": dict(Counter(row["priority"] for row in remaining)),
        "byModule": by_module,
        "cases": remaining,
        "controls": controls,
        "controlsSummary": {"Met": len(fully_met), "Partial": len(partial)},
        "controlsFullyCovered": fully_met,
        "controlsPartial": len(partial),
        "failed": archive.get("failed", []),
        "conditionalAcceptance": archive.get("conditionalAcceptance"),
        "qaFix": archive.get("qaFix"),
    }
    GAP_OUT.write_text(json.dumps(updated, indent=2, ensure_ascii=False) + "\n", encoding="utf-8")
    return len(fully_met), partial


def main():
    covered, groups, total_checks, total_passed, total_failed = load_evidence()
    assert total_failed == 0 and total_passed == total_checks
    met, partial = write_gap_matrix(covered, groups, total_checks, total_passed, total_failed)
    status_counts, by_priority = update_workbook(covered, groups, met, partial)
    write_outcomes_csv()
    print(f"Cycle 2: {len(covered)} cases, {total_passed}/{total_checks} checks; controls {met} Met, Partial {partial}")
    print(f"Wrote {DST}")
    print(f"Wrote {CSV_OUT}")
    print(f"Wrote {GAP_OUT}")
    print("Cumulative status counts:", dict(status_counts))
    print("Cumulative by priority:", {k: dict(v) for k, v in by_priority.items()})


if __name__ == "__main__":
    main()
