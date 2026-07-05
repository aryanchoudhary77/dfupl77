#!/usr/bin/env python3
"""
verify.py — money-path + new-module verification harness.

The production code is plain PHP + MySQL. This harness re-implements the exact
same SQL semantics and business rules against SQLite so the critical logic can
be executed and asserted in CI without a PHP runtime.

Covers (v2): auto-invoice on order placement, cancellation reversal (credit
note + points reversal), non-expiring reward credits + 75-day timely-payment
bonus, reward redemption (credit deduction + inventory + tier gate + refund),
effective/temporary credit limits + freeze, CSV import reconciliation +
rollback, the concurrency race, ledger append-only integrity, and the
credit-limit recommendation edge cases.

Run:  python3 tests/verify.py     (exit code 0 = all passed)
"""

import sqlite3, threading, math, os, tempfile, datetime

TODAY = datetime.date(2026, 6, 15)
POINTS_PER_RUPEE_BASE = 0.01
POINTS_TIMELY_DAYS = 75
POINTS_TIMELY_BONUS_PER_RUPEE = 0.005
CREDIT_ABSOLUTE_CAP = 5000000.0
CATEGORY_MULT = {"New": 1.0, "Developing": 1.0, "Growth": 1.10, "Preferred": 1.25, "Premium": 1.50}
CATEGORY_RANK = {"New": 1, "Developing": 2, "Growth": 3, "Preferred": 4, "Premium": 5}

SCHEMA = """
CREATE TABLE dealers(
  id INTEGER PRIMARY KEY, state TEXT, status TEXT,
  credit_limit REAL, temp_limit REAL, temp_limit_expires TEXT, credit_frozen INTEGER DEFAULT 0,
  outstanding REAL DEFAULT 0, open_order_value REAL DEFAULT 0, grace_days INTEGER DEFAULT 30,
  overdue_flag INTEGER DEFAULT 0, overdue_amount REAL DEFAULT 0,
  category TEXT DEFAULT 'New', pricing_group TEXT DEFAULT 'default', points_balance INTEGER DEFAULT 0);
CREATE TABLE products(id INTEGER PRIMARY KEY, active INTEGER, base_price REAL, gst_rate REAL, moq INTEGER, pack_size INTEGER);
CREATE TABLE dealer_pricing(product_id INTEGER, pricing_group TEXT, net_price REAL);
CREATE TABLE orders(id INTEGER PRIMARY KEY AUTOINCREMENT, dealer_id INTEGER, status TEXT, subtotal REAL, gst_amount REAL, total REAL, invoiced INTEGER DEFAULT 0, import_batch_id INTEGER);
CREATE TABLE invoices(id INTEGER PRIMARY KEY AUTOINCREMENT, order_id INTEGER, dealer_id INTEGER, invoice_date TEXT, due_date TEXT, taxable_value REAL, total REAL, amount_paid REAL DEFAULT 0, status TEXT, import_batch_id INTEGER);
CREATE TABLE ledger_entries(id INTEGER PRIMARY KEY AUTOINCREMENT, dealer_id INTEGER, type TEXT, category TEXT, amount REAL, ref_type TEXT, ref_id INTEGER, balance_after REAL);
CREATE TABLE payments(id INTEGER PRIMARY KEY AUTOINCREMENT, dealer_id INTEGER, amount REAL, status TEXT);
CREATE TABLE points_ledger(id INTEGER PRIMARY KEY AUTOINCREMENT, dealer_id INTEGER, type TEXT, points INTEGER, ref_type TEXT, ref_id INTEGER);
CREATE TABLE rewards(id INTEGER PRIMARY KEY, name TEXT, active INTEGER, credit_cost INTEGER, inventory INTEGER, min_category TEXT);
CREATE TABLE redemptions(id INTEGER PRIMARY KEY AUTOINCREMENT, dealer_id INTEGER, reward_id INTEGER, credit_cost INTEGER, status TEXT);
"""

def r2(x): return round(x + 1e-9, 2)
def cat_mult(c): return CATEGORY_MULT.get(c, 1.0)

class Repo:
    def __init__(self, con, lock=None):
        self.con, self.lock = con, lock

    def dealer(self, did):
        return self.con.execute("SELECT * FROM dealers WHERE id=?", (did,)).fetchone()

    def effective_limit(self, d):
        tl, exp = d["temp_limit"], d["temp_limit_expires"]
        if tl and exp and datetime.date.fromisoformat(exp) >= TODAY:
            return float(tl)
        return float(d["credit_limit"])

    def available(self, did):
        d = self.dealer(did)
        return r2(self.effective_limit(d) - d["outstanding"] - d["open_order_value"])

    def post_ledger(self, did, typ, category, amount, ref_type=None, ref_id=None):
        prev = self.con.execute("SELECT balance_after FROM ledger_entries WHERE dealer_id=? ORDER BY id DESC LIMIT 1", (did,)).fetchone()
        prev = prev[0] if prev else 0.0
        bal = r2(prev + amount if typ == "debit" else prev - amount)
        self.con.execute("INSERT INTO ledger_entries(dealer_id,type,category,amount,ref_type,ref_id,balance_after) VALUES(?,?,?,?,?,?,?)",
                         (did, typ, category, r2(amount), ref_type, ref_id, bal))
        self.con.execute("UPDATE dealers SET outstanding=? WHERE id=?", (bal, did))
        return bal

    def earn_points(self, did, taxable, ref_type, ref_id):
        cat = self.dealer(did)["category"]
        pts = int(math.floor(taxable * POINTS_PER_RUPEE_BASE * cat_mult(cat)))
        if pts > 0:
            self.con.execute("INSERT INTO points_ledger(dealer_id,type,points,ref_type,ref_id) VALUES(?,?,?,?,?)", (did, "earn", pts, ref_type, ref_id))
            self.con.execute("UPDATE dealers SET points_balance=points_balance+? WHERE id=?", (pts, did))
        return pts

    def recompute_overdue(self, did):
        row = self.con.execute("SELECT COALESCE(SUM(total-amount_paid),0) FROM invoices WHERE dealer_id=? AND status<>'paid' AND status<>'cancelled' AND due_date<?", (did, TODAY.isoformat())).fetchone()
        od = r2(row[0])
        self.con.execute("UPDATE dealers SET overdue_flag=?, overdue_amount=? WHERE id=?", (1 if od > 0 else 0, od, did))

    def place_order(self, did, items, simulate_work=None):
        if self.lock: self.lock.acquire()
        try:
            d = self.dealer(did)
            if not d: return {"ok": False, "reason": "not found"}
            if d["status"] != "active": return {"ok": False, "reason": "not active"}
            if d["credit_frozen"]: return {"ok": False, "reason": "frozen"}
            if d["overdue_flag"]: return {"ok": False, "reason": "overdue"}
            group = d["pricing_group"]
            subtotal = gst = 0.0; lines = []
            for it in items:
                p = self.con.execute(
                    "SELECT p.active,p.moq,p.pack_size,p.gst_rate,COALESCE(dp.net_price,p.base_price) "
                    "FROM products p LEFT JOIN dealer_pricing dp ON dp.product_id=p.id AND dp.pricing_group=? WHERE p.id=?",
                    (group, it["product_id"])).fetchone()
                if not p or p[0] != 1: return {"ok": False, "reason": "unavailable"}
                qty = it["qty"]; moq = max(1, p[1]); pack = p[2] or 0
                if qty < moq: return {"ok": False, "reason": "below MOQ"}
                if pack > 0 and qty % pack != 0: return {"ok": False, "reason": "pack multiple"}
                lt = r2(p[4] * qty); subtotal += lt; gst += r2(lt * p[3] / 100); lines.append((it["product_id"], qty, p[4], lt))
            subtotal = r2(subtotal); gst = r2(gst); total = r2(subtotal + gst)
            available = r2(self.effective_limit(d) - d["outstanding"] - d["open_order_value"])
            if simulate_work: simulate_work()
            if total > available:
                return {"ok": False, "reason": f"exceeds {available}", "available": available}
            cur = self.con.execute("INSERT INTO orders(dealer_id,status,subtotal,gst_amount,total) VALUES(?,?,?,?,?)", (did, "pending", subtotal, gst, total))
            oid = cur.lastrowid
            # AUTO-INVOICE at placement
            iv = self.con.execute("INSERT INTO invoices(order_id,dealer_id,invoice_date,due_date,taxable_value,total,status) VALUES(?,?,?,?,?,?,'open')",
                                  (oid, did, TODAY.isoformat(), (TODAY + datetime.timedelta(days=d["grace_days"])).isoformat(), subtotal, total))
            iid = iv.lastrowid
            self.post_ledger(did, "debit", "invoice", total, "invoice", iid)
            self.con.execute("UPDATE orders SET invoiced=1 WHERE id=?", (oid,))
            self.earn_points(did, subtotal, "invoice", iid)
            self.con.commit()
            return {"ok": True, "order_id": oid, "invoice_id": iid, "subtotal": subtotal, "total": total}
        finally:
            if self.lock: self.lock.release()

    def cancel_order(self, oid):
        o = self.con.execute("SELECT * FROM orders WHERE id=?", (oid,)).fetchone()
        if not o or o["status"] == "cancelled": return {"ok": False}
        did = o["dealer_id"]
        inv = self.con.execute("SELECT * FROM invoices WHERE order_id=? AND status<>'cancelled'", (oid,)).fetchone()
        if inv:
            reverse = r2(inv["total"] - inv["amount_paid"])
            if reverse > 0:
                self.post_ledger(did, "credit", "credit_note", reverse, "invoice", inv["id"])
            self.con.execute("UPDATE invoices SET status='cancelled' WHERE id=?", (inv["id"],))
            earned = self.con.execute("SELECT COALESCE(SUM(points),0) FROM points_ledger WHERE ref_type='invoice' AND ref_id=? AND points>0", (inv["id"],)).fetchone()[0]
            bal = self.dealer(did)["points_balance"]
            deduct = min(bal, earned)
            if deduct > 0:
                self.con.execute("INSERT INTO points_ledger(dealer_id,type,points,ref_type,ref_id) VALUES(?,?,?,?,?)", (did, "adjust", -deduct, "invoice", inv["id"]))
                self.con.execute("UPDATE dealers SET points_balance=points_balance-? WHERE id=?", (deduct, did))
        self.con.execute("UPDATE orders SET status='cancelled' WHERE id=?", (oid,))
        self.recompute_overdue(did); self.con.commit()
        return {"ok": True}

    def record_payment(self, did, amount):
        cur = self.con.execute("INSERT INTO payments(dealer_id,amount,status) VALUES(?,?, 'verified')", (did, r2(amount)))
        pid = cur.lastrowid
        self.post_ledger(did, "credit", "payment", amount, "payment", pid)
        remaining = r2(amount)
        for inv in self.con.execute("SELECT * FROM invoices WHERE dealer_id=? AND status NOT IN('paid','cancelled') AND (total-amount_paid)>0 ORDER BY due_date,id", (did,)).fetchall():
            if remaining <= 0: break
            alloc = min(remaining, r2(inv["total"] - inv["amount_paid"]))
            was_paid = inv["status"] == "paid"
            new_paid = r2(inv["amount_paid"] + alloc)
            new_status = "paid" if new_paid >= inv["total"] else "partial"
            self.con.execute("UPDATE invoices SET amount_paid=?, status=? WHERE id=?", (new_paid, new_status, inv["id"]))
            remaining = r2(remaining - alloc)
            if not was_paid and new_status == "paid":
                days = (TODAY - datetime.date.fromisoformat(inv["invoice_date"])).days
                if days <= POINTS_TIMELY_DAYS:
                    cat = self.dealer(did)["category"]
                    bonus = int(math.floor(inv["taxable_value"] * POINTS_TIMELY_BONUS_PER_RUPEE * cat_mult(cat)))
                    if bonus > 0:
                        self.con.execute("INSERT INTO points_ledger(dealer_id,type,points,ref_type,ref_id) VALUES(?,?,?,?,?)", (did, "bonus", bonus, "invoice", inv["id"]))
                        self.con.execute("UPDATE dealers SET points_balance=points_balance+? WHERE id=?", (bonus, did))
        self.recompute_overdue(did); self.con.commit()
        return {"ok": True}

    def redeem_reward(self, did, rid):
        d = self.dealer(did)
        rw = self.con.execute("SELECT * FROM rewards WHERE id=?", (rid,)).fetchone()
        if not rw or rw["active"] != 1: return {"ok": False, "reason": "unavailable"}
        if rw["inventory"] == 0: return {"ok": False, "reason": "oos"}
        if rw["min_category"] and CATEGORY_RANK[d["category"]] < CATEGORY_RANK[rw["min_category"]]:
            return {"ok": False, "reason": "tier"}
        if d["points_balance"] < rw["credit_cost"]: return {"ok": False, "reason": "insufficient"}
        self.con.execute("INSERT INTO points_ledger(dealer_id,type,points,ref_type) VALUES(?,?,?,?)", (did, "redeem", -rw["credit_cost"], "redemption"))
        self.con.execute("UPDATE dealers SET points_balance=points_balance-? WHERE id=?", (rw["credit_cost"], did))
        if rw["inventory"] > 0:
            self.con.execute("UPDATE rewards SET inventory=inventory-1 WHERE id=?", (rid,))
        rcur = self.con.execute("INSERT INTO redemptions(dealer_id,reward_id,credit_cost,status) VALUES(?,?,?, 'requested')", (did, rid, rw["credit_cost"]))
        self.con.commit()
        return {"ok": True, "redemption_id": rcur.lastrowid}

    def cancel_redemption(self, redid):
        red = self.con.execute("SELECT * FROM redemptions WHERE id=?", (redid,)).fetchone()
        self.con.execute("INSERT INTO points_ledger(dealer_id,type,points,ref_type,ref_id) VALUES(?,?,?,?,?)", (red["dealer_id"], "adjust", red["credit_cost"], "redemption", redid))
        self.con.execute("UPDATE dealers SET points_balance=points_balance+? WHERE id=?", (red["credit_cost"], red["dealer_id"]))
        self.con.execute("UPDATE rewards SET inventory=inventory+1 WHERE id=? AND inventory>=0", (red["reward_id"],))
        self.con.execute("UPDATE redemptions SET status='cancelled' WHERE id=?", (redid,))
        self.con.commit()

    def import_orders(self, did, rows, batch_id=1):
        d = self.dealer(did); delta = 0.0
        for r in rows:
            taxable = r["amount"]; total = r2(taxable + r.get("gst", 0)); paid = total if r["status"] == "paid" else 0.0
            self.con.execute("INSERT INTO invoices(dealer_id,invoice_date,due_date,taxable_value,total,amount_paid,status,import_batch_id) VALUES(?,?,?,?,?,?,?,?)",
                             (did, r["date"], r["due"], taxable, total, paid, r["status"], batch_id))
            delta += (total - paid)
        delta = r2(delta)
        if delta > 0: self.post_ledger(did, "debit", "adjustment", delta, "manual", None)
        self.recompute_overdue(did); self.con.commit()
        return delta

    def rollback_orders(self, did, batch_id, delta):
        if delta > 0: self.post_ledger(did, "credit", "adjustment", delta, "manual", None)
        self.con.execute("DELETE FROM invoices WHERE import_batch_id=?", (batch_id,))
        self.recompute_overdue(did); self.con.commit()


def recommend_limit(total12, peak, score, confidence, baseline, current_limit, overdue, category):
    avg = total12 / 12.0
    mult = 3.0 if score >= 80 else (2.0 if score >= 50 else 1.0)
    if avg <= 0 or confidence == "low":
        rec, basis = baseline, "baseline"
    else:
        rec, basis = max(avg * mult, peak), "formula"
    ceiling = min({"New": 100000, "Developing": 300000, "Growth": 700000, "Preferred": 1500000, "Premium": CREDIT_ABSOLUTE_CAP}[category], CREDIT_ABSOLUTE_CAP)
    if rec > ceiling: rec, basis = ceiling, basis + "+capped"
    if overdue > 0 and rec > current_limit: rec, basis = current_limit, basis + "+held"
    return r2(rec), basis, mult


PASS = FAIL = 0
def check(name, cond, extra=""):
    global PASS, FAIL
    if cond: PASS += 1; print(f"  PASS  {name}")
    else: FAIL += 1; print(f"  FAIL  {name}  {extra}")

def fresh(cat="Premium", limit=300000.0, group="premium"):
    con = sqlite3.connect(":memory:"); con.row_factory = sqlite3.Row
    con.executescript(SCHEMA)
    con.execute("INSERT INTO dealers(id,state,status,credit_limit,category,pricing_group) VALUES(1,'Maharashtra','active',?,?,?)", (limit, cat, group))
    con.execute("INSERT INTO products VALUES(1,1,1500,5,4,4)")   # base1500 gst5 moq4 pack4
    con.execute("INSERT INTO products VALUES(2,1,1266,5,10,1)")  # moq10
    con.execute("INSERT INTO dealer_pricing VALUES(1,'premium',1440)")
    con.commit(); return con

print("\n== 1. Auto-invoice on placement, pricing, MOQ ==")
con = fresh(); R = Repo(con)
res = R.place_order(1, [{"product_id": 1, "qty": 8}])
total = res["total"]
check("placed with overlay price (8*1440)", res["ok"] and res["subtotal"] == 11520.0, res)
check("invoice auto-created", con.execute("SELECT COUNT(*) FROM invoices WHERE order_id=?", (res["order_id"],)).fetchone()[0] == 1)
check("outstanding rises to total at placement", R.dealer(1)["outstanding"] == total)
check("available = limit - outstanding", R.available(1) == r2(300000 - total))
check("points earned (Premium x1.5 on taxable)", R.dealer(1)["points_balance"] == int(math.floor(11520*0.01*1.5)))
check("below MOQ rejected", R.place_order(1, [{"product_id": 1, "qty": 2}])["ok"] is False)
check("non-pack-multiple rejected", R.place_order(1, [{"product_id": 1, "qty": 6}])["ok"] is False)

print("\n== 2. Credit gate: over-limit / overdue / inactive / frozen ==")
con = fresh(); R = Repo(con)
check("over-limit rejected", R.place_order(1, [{"product_id": 2, "qty": 300}])["ok"] is False)
con.execute("UPDATE dealers SET credit_frozen=1 WHERE id=1"); con.commit()
check("frozen blocks ordering", R.place_order(1, [{"product_id": 2, "qty": 10}])["ok"] is False)
con.execute("UPDATE dealers SET credit_frozen=0, overdue_flag=1 WHERE id=1"); con.commit()
check("overdue blocks ordering", R.place_order(1, [{"product_id": 2, "qty": 10}])["ok"] is False)
con.execute("UPDATE dealers SET overdue_flag=0, status='suspended' WHERE id=1"); con.commit()
check("suspended blocks ordering", R.place_order(1, [{"product_id": 2, "qty": 10}])["ok"] is False)

print("\n== 3. Effective / temporary limit ==")
con = fresh(limit=100000.0); R = Repo(con)
check("base limit headroom", R.available(1) == 100000.0)
con.execute("UPDATE dealers SET temp_limit=250000, temp_limit_expires=? WHERE id=1", ((TODAY + datetime.timedelta(days=30)).isoformat(),)); con.commit()
check("active temp limit raises headroom", R.available(1) == 250000.0)
con.execute("UPDATE dealers SET temp_limit_expires=? WHERE id=1", ((TODAY - datetime.timedelta(days=1)).isoformat(),)); con.commit()
check("expired temp limit ignored", R.available(1) == 100000.0)

print("\n== 4. Cancellation reverses invoice + points ==")
con = fresh(); R = Repo(con)
o = R.place_order(1, [{"product_id": 1, "qty": 8}]); pts_before = R.dealer(1)["points_balance"]
R.cancel_order(o["order_id"])
check("outstanding restored to 0", R.dealer(1)["outstanding"] == 0.0)
check("invoice marked cancelled", con.execute("SELECT status FROM invoices WHERE id=?", (o["invoice_id"],)).fetchone()[0] == "cancelled")
check("earned points reversed", R.dealer(1)["points_balance"] == 0, R.dealer(1)["points_balance"])
check("available fully restored", R.available(1) == 300000.0)

print("\n== 5. Payment + timely-payment bonus (<=75 days) ==")
con = fresh(); R = Repo(con)
o = R.place_order(1, [{"product_id": 1, "qty": 8}]); base_pts = R.dealer(1)["points_balance"]
R.record_payment(1, o["total"])
expected_bonus = int(math.floor(o["subtotal"]*POINTS_TIMELY_BONUS_PER_RUPEE*1.5))
check("invoice fully paid", con.execute("SELECT status FROM invoices WHERE id=?", (o["invoice_id"],)).fetchone()[0] == "paid")
check("outstanding cleared", R.dealer(1)["outstanding"] == 0.0)
check("timely bonus credited", R.dealer(1)["points_balance"] == base_pts + expected_bonus, (R.dealer(1)["points_balance"], base_pts, expected_bonus))
# Late payment earns no bonus
con = fresh(); R = Repo(con)
o = R.place_order(1, [{"product_id": 1, "qty": 8}]); base_pts = R.dealer(1)["points_balance"]
con.execute("UPDATE invoices SET invoice_date=? WHERE id=?", ((TODAY - datetime.timedelta(days=120)).isoformat(), o["invoice_id"])); con.commit()
R.record_payment(1, o["total"])
check("no bonus for late (>75d) payment", R.dealer(1)["points_balance"] == base_pts, R.dealer(1)["points_balance"])

print("\n== 6. Reward redemption: deduct credits + inventory + gates + refund ==")
con = fresh(cat="Growth", group="default"); R = Repo(con)
con.execute("UPDATE dealers SET points_balance=30000 WHERE id=1")
con.execute("INSERT INTO rewards VALUES(1,'Earbuds',1,22000,5,'Growth')")
con.execute("INSERT INTO rewards VALUES(2,'TV',1,120000,2,'Preferred')")
con.execute("INSERT INTO rewards VALUES(3,'Voucher',1,5000,-1,NULL)"); con.commit()
red = R.redeem_reward(1, 1)
check("redeem deducts credits", red["ok"] and R.dealer(1)["points_balance"] == 8000, R.dealer(1)["points_balance"])
check("inventory decremented", con.execute("SELECT inventory FROM rewards WHERE id=1").fetchone()[0] == 4)
check("insufficient credits rejected", R.redeem_reward(1, 2)["ok"] is False)
check("tier-gated reward rejected (Growth < Preferred)", R.redeem_reward(1, 2)["reason"] == "tier")
check("unlimited-stock reward ok", R.redeem_reward(1, 3)["ok"] is True)
R.cancel_redemption(red["redemption_id"])
check("cancel refunds credits", R.dealer(1)["points_balance"] == 8000 - 5000 + 22000, R.dealer(1)["points_balance"])
check("cancel restores inventory", con.execute("SELECT inventory FROM rewards WHERE id=1").fetchone()[0] == 5)

print("\n== 7. CSV import reconciliation + rollback ==")
con = fresh(); R = Repo(con)
rows = [
    {"date": "2025-09-10", "due": "2025-10-10", "amount": 50000, "gst": 2500, "status": "paid"},
    {"date": "2026-05-01", "due": "2026-05-31", "amount": 40000, "gst": 2000, "status": "open"},  # overdue
    {"date": "2026-06-10", "due": "2026-07-10", "amount": 30000, "gst": 1500, "status": "open"},
]
delta = R.import_orders(1, rows, batch_id=7)
open_bal = r2((40000+2000) + (30000+1500))
check("import raises outstanding by open balances", R.dealer(1)["outstanding"] == open_bal, (R.dealer(1)["outstanding"], open_bal))
check("import flags overdue correctly", R.dealer(1)["overdue_flag"] == 1)
R.rollback_orders(1, 7, delta)
check("rollback clears imported outstanding", R.dealer(1)["outstanding"] == 0.0)
check("rollback removes imported invoices", con.execute("SELECT COUNT(*) FROM invoices WHERE import_batch_id=7").fetchone()[0] == 0)

print("\n== 8. Concurrency: row lock prevents double-spend ==")
def run_two(use_lock):
    dbf = tempfile.mktemp(suffix=".db")
    c0 = sqlite3.connect(dbf); c0.row_factory = sqlite3.Row; c0.executescript(SCHEMA)
    c0.execute("INSERT INTO dealers(id,state,status,credit_limit,category,pricing_group) VALUES(1,'MH','active',300000,'Growth','default')")
    c0.execute("INSERT INTO products VALUES(9,1,200000,0,1,1)")
    c0.commit(); c0.close()
    lock = threading.Lock() if use_lock else None
    results = []; barrier = threading.Barrier(2)
    def worker():
        c = sqlite3.connect(dbf, timeout=30); c.row_factory = sqlite3.Row
        rp = Repo(c, lock); barrier.wait()
        res = rp.place_order(1, [{"product_id": 9, "qty": 1}], simulate_work=(None if use_lock else (lambda: __import__("time").sleep(0.05))))
        results.append(res["ok"]); c.close()
    ts = [threading.Thread(target=worker) for _ in range(2)]
    [t.start() for t in ts]; [t.join() for t in ts]
    c = sqlite3.connect(dbf); out = c.execute("SELECT outstanding FROM dealers WHERE id=1").fetchone()[0]; c.close(); os.unlink(dbf)
    return sum(1 for x in results if x), out
ok_count, out = run_two(use_lock=True)
check("locked: exactly ONE of two racing orders succeeds", ok_count == 1, ok_count)
check("locked: outstanding never exceeds credit limit", out <= 300000, out)

print("\n== 9. Ledger append-only running-balance integrity ==")
con = fresh(); R = Repo(con)
o = R.place_order(1, [{"product_id": 1, "qty": 8}]); R.record_payment(1, 5000); R.cancel_order(o["order_id"])
rows = con.execute("SELECT type,amount,balance_after FROM ledger_entries WHERE dealer_id=1 ORDER BY id").fetchall()
run = 0.0; ok = True
for row in rows:
    run = r2(run + (row["amount"] if row["type"] == "debit" else -row["amount"]))
    if run != row["balance_after"]: ok = False
check("running balance consistent across all entries", ok, [tuple(r) for r in rows])

print("\n== 10. Credit-limit recommendation edge cases ==")
rec, basis, m = recommend_limit(0, 0, 10, "low", 100000, 0, 0, "New")
check("zero history -> baseline", rec == 100000 and "baseline" in basis, (rec, basis))
rec, basis, m = recommend_limit(6000000, 900000, 70, "high", 0, 500000, 0, "Growth")
check("category ceiling caps recommendation", rec == 700000 and "capped" in basis, (rec, basis))
rec, basis, m = recommend_limit(2400000, 300000, 85, "high", 0, 300000, 50000, "Preferred")
check("overdue -> held at current limit", rec == 300000 and "held" in basis, (rec, basis))

print(f"\n==== RESULT: {PASS} passed, {FAIL} failed ====")
raise SystemExit(1 if FAIL else 0)
