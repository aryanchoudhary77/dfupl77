#!/usr/bin/env python3
"""
verify_hq.py — headquarters scoping + QR/UTR payment-approval flow.
Mirrors the SQL semantics in hq.php / community.php / credit.php.
Run: python3 tests/verify_hq.py   (exit 0 = all pass)
"""
import sqlite3
SCHEMA="""
CREATE TABLE dealers(id INTEGER PRIMARY KEY, business_name TEXT, headquarter_id INT, outstanding REAL DEFAULT 0);
CREATE TABLE invoices(id INTEGER PRIMARY KEY AUTOINCREMENT, dealer_id INT, invoice_date TEXT, total REAL, amount_paid REAL DEFAULT 0, status TEXT);
CREATE TABLE payments(id INTEGER PRIMARY KEY AUTOINCREMENT, dealer_id INT, amount REAL, mode TEXT, utr TEXT, screenshot_path TEXT, status TEXT);
CREATE TABLE ledger_entries(id INTEGER PRIMARY KEY AUTOINCREMENT, dealer_id INT, type TEXT, amount REAL, balance_after REAL);
"""
def leaderboard(con, period, hq=None):
    sql="SELECT d.id,d.business_name,COALESCE(SUM(i.total),0) s FROM dealers d JOIN invoices i ON i.dealer_id=d.id AND i.status<>'cancelled' AND substr(i.invoice_date,1,7)=? WHERE 1=1"
    a=[period]
    if hq is not None: sql+=" AND d.headquarter_id=?"; a.append(hq)
    sql+=" GROUP BY d.id HAVING s>0 ORDER BY s DESC"
    return con.execute(sql,a).fetchall()

def post_ledger(con, did, typ, amt):
    prev=con.execute("SELECT balance_after FROM ledger_entries WHERE dealer_id=? ORDER BY id DESC LIMIT 1",(did,)).fetchone()
    prev=prev[0] if prev else 0.0
    bal=round(prev+amt if typ=='debit' else prev-amt,2)
    con.execute("INSERT INTO ledger_entries(dealer_id,type,amount,balance_after) VALUES(?,?,?,?)",(did,typ,amt,bal))
    con.execute("UPDATE dealers SET outstanding=? WHERE id=?",(bal,did))
    return bal

def verify_payment(con, pid):
    p=con.execute("SELECT * FROM payments WHERE id=?",(pid,)).fetchone()
    if not p or p[6]!='pending': return False
    did,amt=p[1],p[2]
    post_ledger(con,did,'credit',amt)
    # allocate oldest open invoice
    for inv in con.execute("SELECT id,total,amount_paid FROM invoices WHERE dealer_id=? AND status<>'paid' ORDER BY id",(did,)).fetchall():
        rem=amt
        bal=inv[1]-inv[2]
        alloc=min(rem,bal)
        ns='paid' if inv[2]+alloc>=inv[1] else 'partial'
        con.execute("UPDATE invoices SET amount_paid=amount_paid+?, status=? WHERE id=?",(alloc,ns,inv[0]))
        break
    con.execute("UPDATE payments SET status='verified' WHERE id=?",(pid,))
    con.commit(); return True

PASS=FAIL=0
def check(n,c,e=""):
    global PASS,FAIL
    (globals().__setitem__('PASS',PASS+1),print(f"  PASS  {n}")) if c else (globals().__setitem__('FAIL',FAIL+1),print(f"  FAIL  {n} {e}"))

con=sqlite3.connect(":memory:"); con.executescript(SCHEMA)
# HQ1: A,B ; HQ2: C
con.executemany("INSERT INTO dealers(id,business_name,headquarter_id) VALUES(?,?,?)",[(1,'A',1),(2,'B',1),(3,'C',2)])
con.executemany("INSERT INTO invoices(dealer_id,invoice_date,total,status) VALUES(?,?,?,?)",
  [(1,'2026-06-01',500000,'open'),(2,'2026-06-02',300000,'open'),(3,'2026-06-03',900000,'open')])
con.commit()

print("\n== HQ-scoped leaderboard ==")
g=leaderboard(con,'2026-06')          # global
h1=leaderboard(con,'2026-06',1)       # HQ1 only
h2=leaderboard(con,'2026-06',2)       # HQ2 only
check("global board includes all 3", len(g)==3 and g[0][0]==3)
check("HQ1 board excludes HQ2 dealer", [r[0] for r in h1]==[1,2])
check("HQ2 board only its dealer", [r[0] for r in h2]==[3])

print("\n== QR / UTR payment approval ==")
# dealer 1 has an open invoice 500000; outstanding seed via opening debit
post_ledger(con,1,'debit',500000)
con.execute("UPDATE invoices SET amount_paid=0 WHERE dealer_id=1")
con.commit()
con.execute("INSERT INTO payments(dealer_id,amount,mode,utr,screenshot_path,status) VALUES(1,200000,'upi_qr','UTR99','pay_1.png','pending')")
pid=con.execute("SELECT last_insert_rowid()").fetchone()[0]
check("payment stored with UTR + screenshot", con.execute("SELECT utr,screenshot_path FROM payments WHERE id=?",(pid,)).fetchone()==('UTR99','pay_1.png'))
before=con.execute("SELECT outstanding FROM dealers WHERE id=1").fetchone()[0]
verify_payment(con,pid)
after=con.execute("SELECT outstanding FROM dealers WHERE id=1").fetchone()[0]
check("verify posts ledger credit (outstanding drops 200000)", round(before-after,2)==200000.0)
check("payment marked verified", con.execute("SELECT status FROM payments WHERE id=?",(pid,)).fetchone()[0]=='verified')

print(f"\n==== RESULT: {PASS} passed, {FAIL} failed ====")
raise SystemExit(1 if FAIL else 0)
