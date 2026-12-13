import copy
import datetime as dt
import unittest
from planner import plan, digest, SCHEMA

NOW=dt.datetime(2026,12,8,8,30,tzinfo=dt.timezone.utc)
H=lambda x: digest(x)

def task(k, after=()):
    return {"id":k,"after":list(after),"inputs":{"source":H(k),"runtime":H("runtime")},"max_age_seconds":3600,"contract_sha256":H("contract-"+k)}

def fixture():
    return {"schema":SCHEMA,"project":"wp-manager","realm":"isolated-qa","environment":"staging","risk":"R3","candidate":H("candidate"),"policy_sha256":H("policy"),"tasks":[task("ui"),task("auth"),task("e2e",["ui","auth"]),task("backup")]}

def evaluate(m,r):
    return plan(m,r,now=NOW)

def receipts(m):
    return {x["id"]:{"fingerprint":x["fingerprint"],"receipt_sha256":H("receipt-"+x["id"]),"observed_at":NOW.isoformat(),"result":"PASS"} for x in evaluate(m,{})["tasks"]}

def statuses(r):
    return {x["id"]:x["status"] for x in r["tasks"]}

class Planner(unittest.TestCase):
    def setUp(self):
        self.m=fixture();self.r=receipts(self.m)
    def test_empty(self):
        self.assertEqual(evaluate(self.m,{})["retest"],3)
        self.assertEqual(evaluate(self.m,{})["blocked"],1)
    def test_reuse(self):
        self.assertEqual(evaluate(self.m,self.r)["reusable"],4)
    def test_never_authorizes(self):
        self.assertFalse(evaluate(self.m,self.r)["release_authorized"])
        self.assertFalse(evaluate(self.m,self.r)["cloud_mutation"])
        self.assertEqual(evaluate(self.m,self.r)["production"],"HOLD")
    def test_new_candidate_same_inputs(self):
        self.m["candidate"]=H("new")
        self.assertEqual(evaluate(self.m,self.r)["reusable"],4)
    def test_delta(self):
        self.m["tasks"][0]["inputs"]["source"]=H("new-ui")
        self.assertEqual(statuses(evaluate(self.m,self.r)),{"auth":"REUSE_CANDIDATE","backup":"REUSE_CANDIDATE","ui":"RETEST","e2e":"BLOCKED_DEPENDENCY"})
    def test_prerequisite_fingerprint(self):
        self.m["tasks"][0]["inputs"]["source"]=H("new-ui")
        new=receipts(self.m);self.r["ui"]=new["ui"]
        self.assertEqual(statuses(evaluate(self.m,self.r))["e2e"],"RETEST")
    def test_context(self):
        for field in ("project","realm","environment"):
            m=copy.deepcopy(self.m);m[field]="other"
            self.assertEqual(evaluate(m,self.r)["reusable"],0)
    def test_policy(self):
        self.m["policy_sha256"]=H("changed")
        self.assertEqual(evaluate(self.m,self.r)["reusable"],0)
    def test_risk(self):
        self.m["risk"]="R4"
        self.assertEqual(evaluate(self.m,self.r)["reusable"],0)
    def test_contract(self):
        self.m["tasks"][0]["contract_sha256"]=H("changed")
        self.assertEqual(statuses(evaluate(self.m,self.r))["ui"],"RETEST")
    def test_stale(self):
        self.r["backup"]["observed_at"]=(NOW-dt.timedelta(seconds=3601)).isoformat()
        self.assertEqual(statuses(evaluate(self.m,self.r))["backup"],"RETEST")
    def test_future(self):
        self.r["backup"]["observed_at"]=(NOW+dt.timedelta(seconds=1)).isoformat()
        self.assertEqual(statuses(evaluate(self.m,self.r))["backup"],"RETEST")
    def test_failed(self):
        self.r["auth"]["result"]="FAIL"
        self.assertEqual(statuses(evaluate(self.m,self.r))["e2e"],"BLOCKED_DEPENDENCY")
    def test_cycle(self):
        self.m["tasks"][0]["after"]=["e2e"]
        self.assertIn("error",evaluate(self.m,self.r))
    def test_unknown_dependency(self):
        self.m["tasks"][0]["after"]=["missing"]
        self.assertIn("error",evaluate(self.m,self.r))
    def test_duplicate(self):
        self.m["tasks"].append(self.m["tasks"][0])
        self.assertIn("error",evaluate(self.m,self.r))
    def test_malformed(self):
        for m in (None,[],{}, {"schema":SCHEMA,"risk":"R0"}):
            self.assertIn("error",evaluate(m,self.r))
    def test_bad_receipt(self):
        self.r["auth"]["receipt_sha256"]="fake"
        self.assertIn("error",evaluate(self.m,self.r))
    def test_naive_time(self):
        self.r["auth"]["observed_at"]="2026-12-08T08:00:00"
        self.assertIn("error",evaluate(self.m,self.r))
    def test_unknown_receipt(self):
        self.r["other"]=self.r["auth"]
        self.assertIn("error",evaluate(self.m,self.r))
    def test_policy_required(self):
        del self.m["policy_sha256"]
        self.assertIn("error",evaluate(self.m,self.r))

if __name__=="__main__":unittest.main(verbosity=2)
