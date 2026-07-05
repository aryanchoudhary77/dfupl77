#!/usr/bin/env python3
"""
verify_engagement.py — leaderboard award + referral bonus logic (mirror of community.php).
Run: python3 tests/verify_engagement.py   (exit 0 = all pass)
"""
import sqlite3
SCHEMA = """
CREATE TABLE dealers(id INTEGER PRIMARY KEY, business_name TEXT, state TEXT, points_balance INTEGER DEFAULT 0);
CREATE TABLE invoices(id INTEGER PRIMARY KEY AUTOINCREMENT, dealer_id INT, invoice_date TEXT, total REAL, status TEXT);
CREATE TABLE points_ledger(id INTEGER PRIMARY KEY AUTOINCREMENT, dealer_id INT, type TEXT, points INT, narration TEXT);
CREATE TABLE leaderboard_awards(id INTEGER PRIMARY KEY AUTOINCREMENT, period_key TEXT UNIQUE, dealer_id INT, credits INT, sales_value REAL);
CREATE TABLE referrals(id INTEGER PRIMARY KEY AUTOINCREMENT, referrer_dealer_id INT, status TEXT, bonus_credits INT DEFAULT 0);
CREATE TABLE app_settings(skey TEXT PRIMARY KEY, svalue TEXT);
"""
def award_bonus(con, did, pts):
    con.execute("INSERT INTO points_ledger(dealer_id,type,points,narration) VALUES(?,?,?,?)", (did,"bonus",pts,"x"))
    con.execute("UPDATE dealers SET points_balance=points_balance+? WHERE id=?", (pts,did))

def leaderboard(con, period, limit=10):
    return con.execute(
        "SELECT d.id, d.business_name, COALESCE(SUM(i.total),0) sales FROM dealers d "
        "JOIN invoices i ON i.dealer_id=d.id AND i.status<>'cancelled' AND substr(i.invoice_date,1,7)=? "
        "GROUP BY d.id HAVING sales>0 ORDER BY sales DESC LIMIT ?", (period, limit)).fetchall()

def setting_get(con, k, dflt):
    r = con.execute("SELECT svalue FROM app_settings WHERE skey=?", (k,)).fetchone()
    return r[0] if r else dflt

def award_leaderboard(con, period):
    if con.execute("SELECT 1 FROM leaderboard_awards WHERE period_key=?", (period,)).fetchone():
        return None
    top = leaderboard(con, period, 1)
    if not top: return None
    credits = int(setting_get(con, "leaderboard_reward_credits", "350"))
    con.execute("INSERT INTO leaderboard_awards(period_key,dealer_id,credits,sales_value) VALUES(?,?,?,?)", (period, top[0][0], credits, top[0][2]))
    award_bonus(con, top[0][0], credits)
    con.commit()
    return {"dealer_id": top[0][0], "credits": credits}

def referral_decide(con, rid, approve):
    ref = con.execute("SELECT * FROM referrals WHERE id=?", (rid,)).fetchone()
    if not ref or ref[2] != "pending": return {"ok": False}
    if not approve:
        con.execute("UPDATE referrals SET status='rejected' WHERE id=?", (rid,)); con.commit()
        return {"ok": True, "approved": False}
    bonus = int(setting_get(con, "referral_bonus_credits", "500"))
    con.execute("UPDATE referrals SET status='approved', bonus_credits=? WHERE id=?", (bonus, rid))
    award_bonus(con, ref[1], bonus); con.commit()
    return {"ok": True, "approved": True, "bonus": bonus}

PASS=FAIL=0
def check(n,c,e=""):
    global PASS,FAIL
    if c: PASS+=1; print(f"  PASS  {n}")
    else: FAIL+=1; print(f"  FAIL  {n}  {e}")

con=sqlite3.connect(":memory:"); con.executescript(SCHEMA)
con.execute("INSERT INTO dealers VALUES(1,'Alpha','MH',0)")
con.execute("INSERT INTO dealers VALUES(2,'Beta','MH',0)")
con.execute("INSERT INTO app_settings VALUES('leaderboard_reward_credits','350')")
con.execute("INSERT INTO app_settings VALUES('referral_bonus_credits','500')")
con.execute("INSERT INTO invoices(dealer_id,invoice_date,total,status) VALUES(1,'2026-06-05',500000,'open')")
con.execute("INSERT INTO invoices(dealer_id,invoice_date,total,status) VALUES(2,'2026-06-05',300000,'open')")
con.commit()

print("\n== Monthly leaderboard award ==")
w = award_leaderboard(con, '2026-06')
check("top seller (Alpha) wins 350 credits", w and w["dealer_id"]==1 and w["credits"]==350)
check("winner balance credited", con.execute("SELECT points_balance FROM dealers WHERE id=1").fetchone()[0]==350)
again = award_leaderboard(con, '2026-06')
check("no double award for same month", again is None and con.execute("SELECT COUNT(*) FROM leaderboard_awards").fetchone()[0]==1)
# editable reward amount
con.execute("UPDATE app_settings SET svalue='1000' WHERE skey='leaderboard_reward_credits'"); con.commit()
w2 = award_leaderboard(con, '2026-07') or {}
con.execute("INSERT INTO invoices(dealer_id,invoice_date,total,status) VALUES(2,'2026-07-03',90000,'open')"); con.commit()
w2 = award_leaderboard(con, '2026-07')
check("reward amount is editable (1000 in Jul)", w2 and w2["credits"]==1000)

print("\n== Referral bonus ==")
con.execute("INSERT INTO referrals(referrer_dealer_id,status) VALUES(1,'pending')")
rid = con.execute("SELECT last_insert_rowid()").fetchone()[0]
before = con.execute("SELECT points_balance FROM dealers WHERE id=1").fetchone()[0]
r = referral_decide(con, rid, True)
check("approval awards 500 to referrer", r["approved"] and con.execute("SELECT points_balance FROM dealers WHERE id=1").fetchone()[0]==before+500)
r2 = referral_decide(con, rid, True)
check("cannot re-decide an approved referral", r2["ok"] is False)
con.execute("INSERT INTO referrals(referrer_dealer_id,status) VALUES(2,'pending')")
rid2 = con.execute("SELECT last_insert_rowid()").fetchone()[0]
b2 = con.execute("SELECT points_balance FROM dealers WHERE id=2").fetchone()[0]
referral_decide(con, rid2, False)
check("rejection awards nothing", con.execute("SELECT points_balance FROM dealers WHERE id=2").fetchone()[0]==b2)

print(f"\n==== RESULT: {PASS} passed, {FAIL} failed ====")
raise SystemExit(1 if FAIL else 0)
