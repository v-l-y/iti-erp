# ITI ERP QA Pack — authoring source

The final, user-facing QA deliverables are in the workspace folder:

[`ITI_ERP_QA_v1.0`](../../ITI_ERP_QA_v1.0/README.md)

This folder holds the reproducible authoring source:

- `_source/content_sources.py` — controls, E2E scenarios/narratives, open decisions, risk register, data packs, decision tables, sources.
- `_source/cases_*.py` — 212 detailed test cases (single source for the workbook and CSV).
- `_source/build_workbook.py` — builds the 13-sheet Excel workbook and import CSV.
- `_source/build_docx.py` — builds the master plan/scenario suite DOCX (then converted to PDF).
- `_source/p0_targeted_probes.mjs` — targeted P0 probes for bootstrap replay, pending-unit ITSU refusal, batch close guard and invalid lifecycle transition.
- `_source/apply_execution_results.py` — creates the Cycle 1 execution-record workbook from the baseline.
- `_source/cycle2_*_probe.mjs` / `cycle2_*_run.ps1` — Cycle 2 remaining P1/P2 probes and isolated clone runners. `cycle2_ux_run.ps1` runs the four UX probes (keyboard, small screens, browsers, performance) with their shared `cycle2_ux_lib/keys/journey/dataset.mjs`.
- `_source/apply_cycle2_results.py` — builds the cumulative Cycle 2 workbook, Cycle 2 case-outcome CSV and current gap matrix from probe evidence.

The pack was generated as a **design baseline**. It does not execute tests or claim the application passes. Dynamic regulatory values must be re-verified against the live official source and signed rule cards before any execution cycle.

Cycle 1 evidence (22-Dec-2026) is in [`ITI_ERP_QA_v1.0/execution_evidence`](../../ITI_ERP_QA_v1.0/execution_evidence/Cycle1_Execution_Report_2026-12-22.md). The execution copy is separate from the untouched baseline workbook.

Cycle 2 evidence and the integrated report (23-Dec-2026) are in [`ITI_ERP_QA_v1.0/execution_evidence/Cycle2_Execution_Report_2026-12-23.md`](../../ITI_ERP_QA_v1.0/execution_evidence/Cycle2_Execution_Report_2026-12-23.md). Current status: 212 Pass / 0 Fail / 0 Not Run, 33/33 controls Met, production NOT approved.
