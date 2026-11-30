"""Leave types and balances: defaults, working-day counting, submit-time checks, approval deduction, ledger and portal."""
import http.cookiejar
import re
import urllib.parse
import urllib.request


def run(call, base, web, password):
    def login(email):
        return call(base, "login", data={"email": email, "password": password})["token"]
    root, hr = login("superadmin@tea.test"), login("manager@tea.test")
    def api(path, data=None, method=None, status=200, token=hr):
        return call(base, path, token, data, method, status)

    # Deterministic approval: the direct manager approves leave in one step.
    workflow = next(w for w in api("system/workflows", token=root) if w["type"] == "leave")
    api(f"system/workflows/{workflow['id']}", {"type": "leave", "enabled": 1, "steps": [{"mode": "any", "manager_level": 1}]}, "PUT", token=root)
    roles = {r["code"]: r["id"] for r in api("system/roles", token=root)}
    employee = api("employees", {"code": "CUTI-01", "name": "Citra Cuti", "department": "Operasional", "position": "Operator",
                                 "contract_type": "Tetap", "contract_start": "2026-01-01"})["id"]
    api("system/users", {"name": "Citra", "email": "cuti@tea.test", "role_id": roles["employee"], "employee_id": employee, "active": 1, "password": password}, token=root)
    worker = login("cuti@tea.test")

    types = {t["name"]: t for t in api("records/leave-types")}
    annual = types["Cuti tahunan"]
    assert annual["deducts_balance"] and annual["default_days"] == 12 and annual["count_basis"] == "workdays"
    api("records/leave-types", token=worker, status=403)
    api("records/balances", token=worker, status=403)

    # Without a balance row the default quota applies; Monday to Sunday counts five working days.
    preview = api("leave/preview?type=Cuti%20tahunan&start_date=2027-03-01&end_date=2027-03-07", token=worker)
    assert preview["days"] == 5 and preview["balance"]["available"] == 12 and preview["after"] == 7 and preview["allowed"]
    assert api("leave/preview?type=Cuti%20tahunan&start_date=2027-03-06&end_date=2027-03-07", token=worker)["allowed"] is False

    # HR sets 6 days plus 1 carried over. Requests are checked against remaining minus pending.
    saved = api("records/balances", {"employee_id": employee, "leave_type_id": annual["id"], "year": 2027, "entitled": 6, "carried": 1, "notes": "Prorata"}, "POST")
    balance = saved["balance_id"]
    assert saved["remaining"] == 7 and saved["entitled"] == 6 and saved["carried"] == 1
    first = api("leave", {"type": "Cuti tahunan", "start_date": "2027-03-01", "end_date": "2027-03-05", "reason": "Liburan"}, token=worker)
    assert first["days"] == 5
    mine = api("leave/balances?year=2027", token=worker)["balances"][0]
    assert mine["pending"] == 5 and mine["available"] == 2 and mine["remaining"] == 7
    api("leave", {"type": "Cuti tahunan", "start_date": "2027-04-05", "end_date": "2027-04-07", "reason": "Keluarga"}, token=worker, status=422)
    api("leave", {"type": "Cuti tahunan", "start_date": "2027-12-30", "end_date": "2028-01-03", "reason": "Akhir tahun"}, token=worker, status=422)
    api("leave", {"type": "Cuti tahunan", "start_date": "2027-03-13", "end_date": "2027-03-14", "reason": "Akhir pekan"}, token=worker, status=422)

    # Approval deducts once and writes the ledger.
    assert api(f"leave/{first['id']}", {"status": "Disetujui"}, "PATCH")["status"] == "Disetujui"
    detail = api(f"records/balances/{balance}")
    assert detail["used"] == 5 and detail["remaining"] == 2 and detail["pending"] == 0
    assert [e["kind"] for e in detail["entries"]][-1] == "Pemakaian"

    # Signed adjustments need a reason and never go below zero unless the type allows it.
    api(f"records/balances/{balance}/adjust", {"days": -2}, "POST", status=422)
    assert api(f"records/balances/{balance}/adjust", {"days": -2, "notes": "Cuti bersama"}, "POST")["remaining"] == 0
    api(f"records/balances/{balance}/adjust", {"days": -1, "notes": "Melebihi"}, "POST", status=422)
    api(f"records/balances/{balance}", method="DELETE", status=409)

    # Per-request limit on a type that does not use a balance.
    personal = types["Izin pribadi"]
    api(f"records/leave-types/{personal['id']}", {**personal, "max_days_per_request": 2, "default_days": None, "description": None}, "PUT")
    api("leave", {"type": "Izin pribadi", "start_date": "2027-05-03", "end_date": "2027-05-05", "reason": "Urusan"}, token=worker, status=422)
    assert api("leave/preview?type=Izin%20pribadi&start_date=2027-05-03&end_date=2027-05-04", token=worker)["deducts_balance"] is False

    # Bulk creation for a new year, with carry-over, never overwrites existing balances.
    made = api("records/balances/generate", {"year": 2028, "leave_type_id": annual["id"], "carry_over": True, "carry_max": 5}, "POST")
    assert made["created"] >= 1
    assert api("records/balances/generate", {"year": 2028, "leave_type_id": annual["id"]}, "POST")["created"] == 0
    row = next(r for r in api("records/balances?year=2028")["rows"] if r["employee_id"] == employee)
    assert row["entitled"] == 12 and row["remaining"] == 12 and row["provisioned"]

    # Portal pages.
    browser = urllib.request.build_opener(urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()))
    page = browser.open(web + "/login").read().decode()
    csrf = re.search(r'name="_token"\s+value="([^"]+)"', page).group(1)
    browser.open(web + "/login", urllib.parse.urlencode({"_token": csrf, "email": "manager@tea.test", "password": password}).encode()).read()
    listing = browser.open(web + "/hr/balances?year=2027").read().decode()
    assert "Citra Cuti" in listing and "Saldo cuti 2027" in listing
    assert "Riwayat mutasi" in browser.open(web + f"/hr/balances/{balance}").read().decode()
    assert "Memotong saldo" in browser.open(web + "/hr/leave-types").read().decode()
    print("PASS: leave types, default quota, working days, pending check, approval deduction, adjustments, bulk balances and portal.")
