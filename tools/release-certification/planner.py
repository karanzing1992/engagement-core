"""Read-only release evidence planner. Not an authorization or execution engine."""
import datetime as dt
import hashlib
import json
import re

HEX = re.compile(r"[0-9a-f]{64}")
ID = re.compile(r"[A-Za-z0-9_.-]{1,128}")
RISK = ("R0", "R1", "R2", "R3", "R4")
SCHEMA = "DLT-RELEASE-CERT-v1"


def digest(obj):
    return hashlib.sha256(json.dumps(obj, sort_keys=True, separators=(",", ":"), allow_nan=False).encode()).hexdigest()


def sha(value):
    return isinstance(value, str) and HEX.fullmatch(value) is not None


def ident(value):
    return isinstance(value, str) and ID.fullmatch(value) is not None


def timestamp(value):
    if not isinstance(value, str):
        raise ValueError("timestamp")
    value = dt.datetime.fromisoformat(value.replace("Z", "+00:00"))
    if value.tzinfo is None:
        raise ValueError("timezone required")
    return value.astimezone(dt.timezone.utc)


def plan(manifest, receipts, *, now):
    """Propose reuse only; all evidence still needs trusted origin/readback.
    Inputs supplied by an authorized adapter, not a candidate's self-assertion.
    Receipt fingerprint includes transitive prerequisite fingerprints.
    """
    result = {"schema": SCHEMA, "classification": "READ_ONLY_PLAN_NOT_ADMISSION",
              "release_authorized": False, "cloud_mutation": False, "production": "HOLD"}
    try:
        if not isinstance(manifest, dict) or not isinstance(receipts, dict):
            raise ValueError("manifest or receipts type")
        if manifest.get("schema") != SCHEMA or manifest.get("risk") not in RISK:
            raise ValueError("schema or risk")
        context = {k: manifest[k] for k in ("project", "realm", "environment")}
        if not all(ident(v) for v in context.values()) or not sha(manifest.get("candidate")):
            raise ValueError("context or candidate")
        if not sha(manifest.get("policy_sha256")):
            raise ValueError("policy fingerprint")
        if not isinstance(now, dt.datetime) or now.tzinfo is None:
            raise ValueError("trusted current time required")
        now = now.astimezone(dt.timezone.utc)
        tasks = manifest["tasks"]
        if not isinstance(tasks, list) or not 0 < len(tasks) <= 200:
            raise ValueError("task count")
        by_id = {}
        for t in tasks:
            if not isinstance(t, dict) or set(t) != {"id", "after", "inputs", "max_age_seconds", "contract_sha256"}:
                raise ValueError("task shape")
            k = t["id"]
            if not ident(k) or k in by_id or not sha(t["contract_sha256"]):
                raise ValueError("task identity or contract")
            a = t["after"]
            if not isinstance(a, list) or not all(ident(x) for x in a) or len(set(a)) != len(a):
                raise ValueError("dependency shape")
            inputs = t["inputs"]
            if not isinstance(inputs, dict) or not inputs or not all(ident(n) and sha(v) for n, v in inputs.items()):
                raise ValueError("input fingerprints")
            age = t["max_age_seconds"]
            if type(age) is not int or not 0 < age <= 31536000:
                raise ValueError("freshness window")
            by_id[k] = t
        if not all(set(t["after"]) <= set(by_id) for t in tasks):
            raise ValueError("unknown dependency")
        if not set(receipts) <= set(by_id):
            raise ValueError("unknown receipt task")
        remaining = set(by_id)
        rows = {}
        while remaining:
            ready = sorted(k for k in remaining if set(by_id[k]["after"]) <= set(rows))
            if not ready:
                raise ValueError("dependency cycle")
            for k in ready:
                t = by_id[k]
                fp = digest({"schema": SCHEMA, "context": context,
                             "risk": manifest["risk"], "policy": manifest["policy_sha256"],
                             "task": t, "dependencies": {d: rows[d]["fingerprint"] for d in sorted(t["after"])}})
                r = receipts.get(k)
                status, reason = "RETEST", "missing receipt"
                if any(rows[d]["status"] != "REUSE_CANDIDATE" for d in t["after"]):
                    status, reason = "BLOCKED_DEPENDENCY", "prerequisite evidence requires verification"
                elif r is not None:
                    if not isinstance(r, dict) or set(r) != {"fingerprint", "receipt_sha256", "observed_at", "result"}:
                        raise ValueError("receipt shape")
                    if not sha(r["fingerprint"]) or not sha(r["receipt_sha256"]):
                        raise ValueError("receipt digest")
                    age = (now - timestamp(r["observed_at"])).total_seconds()
                    if r["fingerprint"] != fp:
                        reason = "changed input, context, policy, or prerequisite"
                    elif r["result"] != "PASS":
                        reason = "previous result not passing"
                    elif not 0 <= age <= t["max_age_seconds"]:
                        reason = "stale or future receipt"
                    else:
                        status, reason = "REUSE_CANDIDATE", "matching fresh fingerprint; authority verification required"
                rows[k] = {"id": k, "fingerprint": fp, "status": status, "reason": reason}
                remaining.remove(k)
        result.update(candidate=manifest["candidate"], tasks=list(rows.values()),
                      reusable=sum(r["status"] == "REUSE_CANDIDATE" for r in rows.values()),
                      retest=sum(r["status"] == "RETEST" for r in rows.values()),
                      blocked=sum(r["status"] == "BLOCKED_DEPENDENCY" for r in rows.values()))
    except (ValueError, TypeError, KeyError, AttributeError, OverflowError):
        result.update(error="invalid manifest or receipt contract", tasks=[])
    return result
