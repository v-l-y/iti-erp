"""Shared test-case constructor and integrity checks."""


def C(case_id, module, title, objective, ctype, priority, role, data, steps, expected,
      rc, e2e, automation="Partial"):
    expected_set = {"E2E", "Functional", "Negative", "Boundary", "Security", "Data Integrity",
                    "Integration", "Regression", "Non-functional", "Operational", "Privacy", "Usability",
                    "Validation", "Scope guard", "Financial"}
    if ctype not in expected_set:
        raise ValueError(f"{case_id}: invalid type {ctype}")
    if priority not in {"P0", "P1", "P2"}:
        raise ValueError(f"{case_id}: invalid priority {priority}")
    if automation not in {"Yes", "Partial", "No"}:
        raise ValueError(f"{case_id}: invalid automation {automation}")
    if not steps or not expected:
        raise ValueError(f"{case_id}: missing steps/expected")
    return {
        "id": case_id,
        "module": module,
        "title": title,
        "objective": objective,
        "type": ctype,
        "priority": priority,
        "role": role,
        "data": data,
        "steps": "\n".join(f"{i}. {s}" for i, s in enumerate(steps, 1)),
        "expected": "\n".join(f"{i}. {s}" for i, s in enumerate(expected, 1)),
        "rc": rc,
        "e2e": e2e,
        "automation": automation,
    }
