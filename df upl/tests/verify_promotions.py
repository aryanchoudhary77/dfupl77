#!/usr/bin/env python3
"""
verify_promotions.py — verifies the Scheme Tracker + Dealer Target System.

Mirrors the PHP logic in shared/schemes.php against SQLite:
  * units / value scheme progress within the scheme window
  * tier eligibility gate
  * reward credits awarded exactly ONCE on completion (idempotent)
  * monthly target achieved vs target percentage
Run:  python3 tests/verify_promotions.py   (exit 0 = all pass)
"""
import sqlite3, datetime, math

TODAY = datetime.date(2026, 6, 15)
RANK = {"New": 1, "Developing": 2, "Growth": 3, "Preferred": 4, "Premium": 5}

SCHEMA = """
CREATE TABLE dealers(id INTEGER PRIMARY KEY, category TEXT, points_balance INTEGER DEFAULT 0);
CREATE TABLE orders(id INTEGER PRIMARY KEY AUTOINCREMENT, dealer_id INT, status TEXT, total REAL, created_at TEXT);
CREATE TABLE order_items(id INTEGER PRIMARY KEY AUTOINCREMENT, order_id INT, product_id INT, qty INT, line_total REAL, category TEXT);
CREATE TABLE invoices(id INTEGER PRIMARY KEY AUTOINCREMENT, dealer_id INT, invoice_date TEXT, total REAL, status TEXT);
CREATE TABLE schemes(id INTEGER PRIMARY KEY, name TEXT, scheme_type TEXT, target_units INT, target_value REAL,
       reward_credits INT, product_id INT, category TEXT, scope_category TEXT, start_date TEXT, end_date TEXT, active INT);
CREATE TABLE scheme_awards(id INTEGER PRIMARY KEY AUTOINCREMENT, scheme_id INT, dealer_id INT, credits INT, UNIQUE(scheme_id, dealer_id));
CREATE TABLE points_ledger(id INTEGER PRIMARY KEY AUTOINCREMENT, dealer_id INT, type TEXT, points INT);
CREATE TABLE dealer_targets(dealer_id INT, period_key TEXT, target_amount REAL, UNIQUE(dealer_id, period_key));
"""

def scheme_eligible(s, dealer):
    return not s["scope_category"] or RANK[dealer["category"]] >= RANK[s["scope_category"]]

def scheme_achieved(con, s, did):
    win = (s["start_date"], s["end_date"])
    if s["scheme_type"] == "units":
        q = ("SELECT COALESCE(SUM(oi.qty),0) FROM order_items oi JOIN orders o ON o.id=oi.order_id "
             "WHERE o.dealer_id=? AND o.status<>'cancelled' AND date(o.created_at) BETWEEN ? AND ?")
        args = [did, *win]
        if s["product_id"]:
            q += " AND oi.product_id=?"; args.append(s["product_id"])
        elif s["category"]:
            q += " AND oi.category=?"; args.append(s["category"])
        return float(con.execute(q, args).fetchone()[0])
    # value
    if s["category"]:
        return float(con.execute("SELECT COALESCE(SUM(oi.line_total),0) FROM order_items oi JOIN orders o ON o.id=oi.order_id "
                                 "WHERE o.dealer_id=? AND o.status<>'cancelled' AND date(o.created_at) BETWEEN ? AND ? AND oi.category=?",
                                 [did, *win, s["category"]]).fetchone()[0])
    return float(con.execute("SELECT COALESCE(SUM(total),0) FROM orders WHERE dealer_id=? AND status<>'cancelled' AND date(created_at) BETWEEN ? AND ?",
                             [did, *win]).fetchone()[0])

def evaluate_schemes(con, did):
    dealer = dict(con.execute("SELECT * FROM dealers WHERE id=?", (did,)).fetchone())
    total = 0
    for s in [dict(r) for r in con.execute("SELECT * FROM schemes WHERE active=1 AND ? BETWEEN start_date AND end_date", (TODAY.isoformat(),)).fetchall()]:
        if not scheme_eligible(s, dealer):
            continue
        target = s["target_units"] if s["scheme_type"] == "units" else s["target_value"]
        achieved = scheme_achieved(con, s, did)
        if target and achieved >= target:
            if con.execute("SELECT 1 FROM scheme_awards WHERE scheme_id=? AND dealer_id=?", (s["id"], did)).fetchone():
                continue
            con.execute("INSERT INTO scheme_awards(scheme_id,dealer_id,credits) VALUES(?,?,?)", (s["id"], did, s["reward_credits"]))
            con.execute("INSERT INTO points_ledger(dealer_id,type,points) VALUES(?,?,?)", (did, "bonus", s["reward_credits"]))
            con.execute("UPDATE dealers SET points_balance=points_balance+? WHERE id=?", (s["reward_credits"], did))
            total += s["reward_credits"]
    con.commit()
    return total

def target_progress(con, did, period):
    row = con.execute("SELECT target_amount FROM dealer_targets WHERE dealer_id=? AND period_key=?", (did, period)).fetchone()
    target = float(row[0]) if row else 0.0
    achieved = float(con.execute("SELECT COALESCE(SUM(total),0) FROM invoices WHERE dealer_id=? AND status<>'cancelled' AND substr(invoice_date,1,7)=?", (did, period)).fetchone()[0])
    pct = min(100, round(achieved / target * 100)) if target > 0 else 0
    return {"target": target, "achieved": achieved, "pct": pct}

PASS = FAIL = 0
def check(name, cond, extra=""):
    global PASS, FAIL
    if cond: PASS += 1; print(f"  PASS  {name}")
    else: FAIL += 1; print(f"  FAIL  {name}  {extra}")

con = sqlite3.connect(":memory:"); con.row_factory = sqlite3.Row; con.executescript(SCHEMA)
con.execute("INSERT INTO dealers VALUES(1,'Growth',0)")
# Units scheme: 50 units of product 3, reward 200, Kharif window
con.execute("INSERT INTO schemes VALUES(1,'Urea Push','units',50,NULL,200,3,NULL,NULL,'2026-04-01','2026-09-30',1)")
# Value scheme tier-gated to Preferred (Growth dealer NOT eligible)
con.execute("INSERT INTO schemes VALUES(2,'Premium Bonus','value',NULL,500000,1000,NULL,NULL,'Preferred','2026-04-01','2026-09-30',1)")
con.commit()

print("\n== Scheme Tracker ==")
# buy 30 units of product 3
con.execute("INSERT INTO orders(dealer_id,status,total,created_at) VALUES(1,'processing',38000,'2026-05-10')")
oid = con.execute("SELECT last_insert_rowid()").fetchone()[0]
con.execute("INSERT INTO order_items(order_id,product_id,qty,line_total,category) VALUES(?,?,?,?,?)", (oid,3,30,38000,'Fertilisers'))
con.commit()
evaluate_schemes(con, 1)
check("not awarded before threshold (30/50)", con.execute("SELECT COUNT(*) FROM scheme_awards").fetchone()[0] == 0)

# buy 25 more units (total 55 >= 50)
con.execute("INSERT INTO orders(dealer_id,status,total,created_at) VALUES(1,'processing',32000,'2026-06-05')")
oid = con.execute("SELECT last_insert_rowid()").fetchone()[0]
con.execute("INSERT INTO order_items(order_id,product_id,qty,line_total,category) VALUES(?,?,?,?,?)", (oid,3,25,32000,'Fertilisers'))
con.commit()
awarded = evaluate_schemes(con, 1)
check("awarded on crossing threshold", awarded == 200 and con.execute("SELECT points_balance FROM dealers WHERE id=1").fetchone()[0] == 200)
# idempotency
awarded2 = evaluate_schemes(con, 1)
check("no double award on re-evaluation", awarded2 == 0 and con.execute("SELECT COUNT(*) FROM scheme_awards").fetchone()[0] == 1)
check("tier-gated scheme not awarded to Growth dealer", con.execute("SELECT COUNT(*) FROM scheme_awards WHERE scheme_id=2").fetchone()[0] == 0)

# units outside the window should not count
con.execute("INSERT INTO orders(dealer_id,status,total,created_at) VALUES(1,'processing',9000,'2025-01-01')")
oid = con.execute("SELECT last_insert_rowid()").fetchone()[0]
con.execute("INSERT INTO order_items(order_id,product_id,qty,line_total,category) VALUES(?,?,?,?,?)", (oid,3,99,9000,'Fertilisers'))
con.commit()
s = dict(con.execute("SELECT * FROM schemes WHERE id=1").fetchone())
check("out-of-window purchases excluded", scheme_achieved(con, s, 1) == 55)

print("\n== Dealer Target System ==")
con.execute("INSERT INTO dealer_targets VALUES(1,'2026-06',100000)")
con.execute("INSERT INTO invoices(dealer_id,invoice_date,total,status) VALUES(1,'2026-06-02',40000,'open')")
con.execute("INSERT INTO invoices(dealer_id,invoice_date,total,status) VALUES(1,'2026-06-20',25000,'paid')")
con.execute("INSERT INTO invoices(dealer_id,invoice_date,total,status) VALUES(1,'2026-05-30',99999,'open')")  # different month
con.commit()
tp = target_progress(con, 1, '2026-06')
check("target achieved sums current month only", tp["achieved"] == 65000)
check("target pct correct (65000/100000)", tp["pct"] == 65)

print(f"\n==== RESULT: {PASS} passed, {FAIL} failed ====")
raise SystemExit(1 if FAIL else 0)
