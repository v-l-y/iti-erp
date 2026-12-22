"""Apply Cycle 2 probe evidence to the cumulative execution record and gap matrix.

Inputs (never modified):
  ITI_ERP_QA_v1.0/ITI_ERP_Execution_Record_Cycle1_2026-12-22.xlsx
  ITI_ERP_QA_v1.0/execution_evidence/cycle2_*.json (five complete group files)
  ITI_ERP_QA_v1.0/execution_evidence/Cycle1_Remaining_Scope_and_Control_Gaps.json

Outputs:
  ITI_ERP_QA_v1.0/ITI_ERP_Execution_Record_Cycle2_2026-12-23.xlsx
  ITI_ERP_QA_v1.0/Cycle2_Case_Outcomes_2026-12-23.csv
  ITI_ERP_QA_v1.0/execution_evidence/remaining-scope-and-control-gaps.json

Only cases asserted Pass in a complete Cycle 2 evidence file are marked Pass.
Every other case stays Not Run.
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
CANDIDATE = "b362565 + QA working-tree fixes (AdmissionForm/AdmissionReview/ExaminationApi)"
EVIDENCE_FILES = [
    "cycle2_acad_adm_run2.json",
    "cycle2_core_run1.json",
    "cycle2_exam_run1.json",
    "cycle2_fees_run1.json",
    "cycle2_student_ops_run1.json",
]
EXPECTED_REMAINING = {"UX-001", "UX-003", "UX-005", "UX-006"}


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


def update_workbook(covered):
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
    assert remaining_seen == EXPECTED_REMAINING, sorted(remaining_seen ^ EXPECTED_REMAINING)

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
        3: "Isolated local QA clones iti_erp_test_qa2212zacad / zcore / zexam / zfees / zstu",
        4: "2026-12-22",
        5: DAY,
        6: "Cycle 2 - remaining 74 P1/P2 cases: 70 executed (61 P1 + 9 P2), 4 UX Not Run",
        7: EXECUTOR,
        8: 70,
        9: 70,
        10: 0,
        11: 0,
        12: "70/74 remaining Pass; overall 208/212 Pass, 0 Fail, 4 Not Run; 31/33 controls Met, 2 Partial; PRODUCTION NOT APPROVED",
        13: "ITI_ERP_QA_v1.0/execution_evidence/cycle2_*.json; Cycle2_Execution_Report_2026-12-23.md",
        14: (
            "Group checks 188/188: acad_adm 41/41 (21 cases; ADM evidence rerun), core 29/29 (14), "
            "exam_sidh_cert 11/11 (11), fees 92/92 (11), student_ops 15/15 (13). "
            "Remaining: UX-001 (P1), UX-003/UX-005/UX-006 (P2). No Cycle 2 product defects."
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
        5: "QA Cycle 2 on b362565 + QA working-tree fixes (AdmissionForm/AdmissionReview/ExaminationApi); PHP 8.3.33; MariaDB 10.4.32",
        6: "b362565 baseline + uncommitted QA working-tree fixes; no Cycle 2 commit yet",
        7: "Isolated local QA clones iti_erp_test_qa2212zacad/zcore/zexam/zfees/zstu with per-group local APIs; synthetic only",
        8: ".qa_work/base-z.sql disposable clone reset per group (iti_erp_test_qa2212z*); synthetic only",
        10: "Cycle 2 - remaining 74 P1/P2 cases, 22-23 Dec 2026",
        11: "QA Cycle 2 (automated)",
        12: "No Cycle 2 approval recorded. Cycle 1 user-supplied conditional approvals (22-Dec-2026) are preserved in the Cycle 1 packet/workbook and cover Cycle 1 closure only; production deployment remains NOT APPROVED.",
    }
    for row, value in identity.items():
        so.cell(row, 2).value = value
    gates = {
        27: ("Met", "All 115 P0 cases Pass (Cycle 1 evidence); unaffected by Cycle 2 P1/P2 scope."),
        28: ("Met", "No open S1/S2 defect; QA-C1-001..004 fixed/retested; no Cycle 2 product defects."),
        29: ("Not Met", "31/33 controls fully Met; RC-23 and RC-32 remain Partial pending UX-006 and UX-001/003/005/006."),
        30: ("Met", "RCARD-01..05 approved by Compliance & Product Owner 22-Dec-2026; unchanged in Cycle 2."),
        31: ("Met", "Security/privacy checks Pass; Cycle 2 security cases 3/3 Pass on isolated QA clones."),
        32: ("Met", "Fee cases Pass including all 11 remaining fee cases (92/92 checks) on synthetic data."),
        33: ("Met", "Cycle 1 disposable operational rehearsal 15/15 technical checks; Cycle 2 ops cases Pass; production rehearsal still required before production decision."),
        34: ("Not Met", "No Cycle 2/production sign-off; Cycle 1 conditional acceptance is historical. UX-001/003/005/006 remain Not Run."),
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
        "closure only and does not approve production. Remaining scope: UX-001 (P1), "
        "UX-003/UX-005/UX-006 (P2), plus production operational rehearsal and master pre-check."
    )

    wb.properties.title = "ITI ERP - QA Cycle 2 Cumulative Execution Record (2026-12-23)"
    wb.properties.description = (
        "Cumulative execution record: Cycle 1 138 Pass / 74 Not Run plus Cycle 2 70 Pass / 4 Not Run. "
        "Overall 208/212 Pass, 0 Fail, 4 Not Run (UX-001/003/005/006); 31/33 controls Met, 2 Partial. "
        "Cycle 2 checks 188/188 on isolated synthetic QA clones. PRODUCTION NOT APPROVED."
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
    assert len(scope_ids) == 74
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
    assert {row["id"] for row in remaining} == EXPECTED_REMAINING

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
    assert len(controls) == 33 and len(fully_met) == 31 and partial == ["RC-23", "RC-32"]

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


def main():
    covered, groups, total_checks, total_passed, total_failed = load_evidence()
    assert len(covered) == 70, len(covered)
    assert total_checks == 188 and total_passed == 188 and total_failed == 0
    status_counts, by_priority = update_workbook(covered)
    write_outcomes_csv()
    write_gap_matrix(covered, groups, total_checks, total_passed, total_failed)
    print(f"Wrote {DST}")
    print(f"Wrote {CSV_OUT}")
    print(f"Wrote {GAP_OUT}")
    print("Cumulative status counts:", dict(status_counts))
    print("Cumulative by priority:", {k: dict(v) for k, v in by_priority.items()})


if __name__ == "__main__":
    main()
