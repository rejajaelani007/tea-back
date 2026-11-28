"""Reimbursement, organisation, data scopes and Finance settlement against the disposable servers of integration.py.

The scenario follows the end-to-end demonstration: HR configures categories and a rule, an employee submits from the
mobile API, approvers chosen by the reporting line decide, Finance pays and the employee sees "Sudah dibayar".
"""
import datetime as dt
import http.cookiejar
import json
import os
import re
import sqlite3
import struct
import threading
import time
import urllib.error
import urllib.parse
import urllib.request
import uuid
import zlib

WIB = dt.timezone(dt.timedelta(hours=7))


def png(width=320, height=240, seed=0):
    """Small valid grayscale PNG large enough to pass the 200 px readability check."""
    raw = b"".join(b"\x00" + bytes(((x * 7 + y * 3 + seed) % 256) for x in range(width)) for y in range(height))
    def chunk(kind, data):
        return struct.pack(">I", len(data)) + kind + data + struct.pack(">I", zlib.crc32(kind + data) & 0xFFFFFFFF)
    return b"\x89PNG\r\n\x1a\n" + chunk(b"IHDR", struct.pack(">IIBBBBB", width, height, 8, 0, 0, 0, 0)) + chunk(b"IDAT", zlib.compress(raw)) + chunk(b"IEND", b"")


def raw(base, path, token=None, data=None, method=None, files=None):
    headers = {"Accept": "application/json"}
    if token:
        headers["Authorization"] = "Bearer " + token
    body = None
    if files is not None:
        boundary = uuid.uuid4().hex
        parts = [f'--{boundary}\r\nContent-Disposition: form-data; name="{k}"\r\n\r\n{v}\r\n'.encode() for k, v in (data or {}).items()]
        for name, (filename, content, ctype) in files.items():
            parts.append(f'--{boundary}\r\nContent-Disposition: form-data; name="{name}"; filename="{filename}"\r\nContent-Type: {ctype}\r\n\r\n'.encode() + content + b"\r\n")
        parts.append(f"--{boundary}--\r\n".encode())
        body = b"".join(parts)
        headers["Content-Type"] = "multipart/form-data; boundary=" + boundary
    elif data is not None:
        body = json.dumps(data).encode()
        headers["Content-Type"] = "application/json"
    request = urllib.request.Request(base + "/api/v1/" + path, data=body, method=method, headers=headers)
    try:
        response = urllib.request.urlopen(request, timeout=60)
    except urllib.error.HTTPError as error:
        response = error
    with response:
        content = response.read()
        kind = response.headers.get_content_type()
        return response.status, (json.loads(content) if content and kind == "application/json" else content)


def run(call, base, web, password):
    today = dt.datetime.now(WIB).date()
    def login(email):
        return call(base, "login", data={"email": email, "password": password})["token"]
    root, hr, worker = login("superadmin@tea.test"), login("manager@tea.test"), login("employee@tea.test")
    def api(path, data=None, method=None, status=200, token=root):
        return call(base, path, token, data, method, status)
    def upload(token, rid, content, filename="struk.png", ctype="image/png", key=None, status=200):
        code, body = raw(base, f"reimbursements/{rid}/attachments", token, {"client_uuid": key or str(uuid.uuid4())}, "POST", {"file": (filename, content, ctype)})
        assert code == status, (code, status, body)
        return body

    roles = {r["code"]: r["id"] for r in api("system/roles")}
    me = api("me", token=worker)
    nadia = me["employee"]["id"]
    assert "reimbursements" in me["menus"] and "create" in me["menus"]["reimbursements"]["actions"]
    assert me["menus"]["reimbursements"]["scope"] == "own" and "unread" in me
    boss = api("me", token=hr)["employee"]["id"]

    # Organisation: Raka (HR Manager) -> Sinta (Supervisor) -> Nadia. Another employee sits outside the team.
    def employee(code, name, manager, department="Operasional", position="Supervisor"):
        return api("employees", {"code": code, "name": name, "department": department, "position": position, "contract_type": "Tetap",
                                 "contract_start": "2026-01-01", "manager_id": manager}, token=hr)["id"]
    def account(email, role, employee_id=None):
        data = {"name": email.split("@")[0].title(), "email": email, "role_id": roles[role], "active": 1, "password": password}
        if employee_id:
            data["employee_id"] = employee_id
        api("system/users", data)
        return login(email)
    sinta = employee("SPV-01", "Sinta Supervisor", boss)
    other_id = employee("OPS-09", "Bima Operator", boss, position="Operator")
    finance_id = employee("FIN-01", "Fajar Finance", boss, department="Keuangan", position="Finance Manager")
    spv, other = account("spv@tea.test", "supervisor", sinta), account("other@tea.test", "employee", other_id)
    fin, fin2 = account("fin@tea.test", "finance-manager", finance_id), account("fin2@tea.test", "finance-staff")
    spv2 = account("spv2@tea.test", "supervisor")
    node = api(f"organization/nodes/{nadia}", token=hr)
    api(f"organization/employees/{nadia}", {"department_id": node["department_id"], "position_id": node["position_id"], "manager_id": nadia}, "PUT", 422, hr)
    api(f"organization/employees/{boss}", {"department_id": node["department_id"], "position_id": node["position_id"], "manager_id": nadia}, "PUT", 422, hr)
    placed = api(f"organization/employees/{nadia}", {"department_id": node["department_id"], "position_id": node["position_id"], "manager_id": sinta,
                                                     "notes": "Masuk tim supervisor"}, "PUT", token=hr)
    assert placed["manager"]["id"] == sinta and len(placed["history"]) >= 2
    roots = api("organization/tree", token=hr)["nodes"]
    assert any(n["id"] == boss for n in roots)
    branch = api(f"organization/tree?parent={boss}", token=hr)["nodes"]
    assert any(n["id"] == sinta and n["children"] >= 1 for n in branch)
    found = api("organization/search?q=Nadia", token=hr)
    assert found[0]["id"] == nadia and found[0]["path"] == [boss, sinta]
    api("organization/tree", token=worker, status=403)
    positions = api("records/positions", token=hr)
    parent, child = positions[0]["id"], positions[1]["id"]
    api(f"records/positions/{child}", {**positions[1], "parent_id": parent, "code": None, "description": None, "level_id": None, "department_id": None, "role_id": None}, "PUT", token=hr)
    api(f"records/positions/{parent}", {**positions[0], "parent_id": child, "code": None, "description": None, "level_id": None, "department_id": None, "role_id": None}, "PUT", 422, hr)
    assert isinstance(api("organization/mapping", token=hr), list)

    # HR configures categories; the administrator configures the rule Supervisor -> next manager -> Finance.
    field = api("records/reimbursement-categories", {"code": "ulp", "name": "Uji lapangan", "max_amount": 1000000, "proof_required": 1,
                                                    "special_approval": 0, "active": 1}, token=hr)
    assert field["code"] == "ULP"
    phone = api("records/reimbursement-categories", {"code": "PLS", "name": "Pulsa dinas", "proof_required": 0, "special_approval": 0, "active": 1}, token=hr)
    special = api("records/reimbursement-categories", {"code": "KHS", "name": "Khusus direksi", "proof_required": 0, "special_approval": 1, "active": 1}, token=hr)
    api("records/reimbursement-categories", {"code": "X", "name": "Tanpa izin", "proof_required": 1, "special_approval": 0, "active": 1}, token=worker, status=403)
    rule = api("system/workflows", {"type": "reimbursements", "name": "Supervisor, manager, Finance", "priority": 10, "enabled": 1, "category_id": field["id"],
                                    "steps": [{"mode": "any", "manager_level": 1, "name": "Supervisor"}, {"mode": "any", "manager_level": 2, "name": "Manager"},
                                              {"mode": "any", "roles": [roles["finance-manager"]], "name": "Finance"}]})["id"]
    api("system/workflows", {"type": "reimbursements", "name": "Khusus", "priority": 5, "enabled": 1, "category_id": special["id"],
                             "steps": [{"mode": "any", "roles": [roles["warehouse-staff"]], "name": "Tanpa approver"}]})
    api("system/workflows", {"type": "leave", "enabled": 1, "steps": [{"mode": "any", "manager": 1}]}, status=422)
    preview = api(f"system/workflows/simulate?employee_id={nadia}&category_id={field['id']}&amount=450000")
    assert preview["rule"]["id"] == rule and not preview["problems"], preview
    assert [s["approvers"][0]["account_id"] for s in preview["steps"][:2]] == [api("me", token=spv)["account"]["id"], api("me", token=hr)["account"]["id"]]
    standard = api(f"system/workflows/simulate?employee_id={nadia}&category_id={phone['id']}&amount=50000")
    assert standard["rule"]["name"] == "Standar"

    # Draft: idempotent creation, partial save, validation on submit, private receipts.
    options = api("reimbursements/options", token=worker)
    assert any(c["id"] == field["id"] for c in options["categories"]) and "Transfer bank" in options["methods"]
    key = str(uuid.uuid4())
    draft = api("reimbursements", {"client_uuid": key, "category_id": field["id"]}, token=worker)
    assert draft["status"] == "Draft" and draft["number"].startswith("RB-") and draft["status_label"] == "Draf"
    assert api("reimbursements", {"client_uuid": key, "category_id": field["id"]}, token=worker)["id"] == draft["id"]
    rid = draft["id"]
    api(f"reimbursements/{rid}", {"transaction_date": (today + dt.timedelta(days=2)).isoformat()}, "PUT", 422, worker)
    api(f"reimbursements/{rid}", {"transaction_date": today.isoformat(), "amount": 1500000, "description": "Bensin dan tol ke lokasi pelanggan",
                                  "payment_method": "Transfer bank", "bank_name": "BCA", "account_holder": "Nadia Putri", "account_number": "1234 5678 90"}, "PUT", token=worker)
    api(f"reimbursements/{rid}/submit", {"version": 1}, "POST", 422, worker)  # over the category limit and without proof
    api(f"reimbursements/{rid}", {"amount": 450000}, "PUT", token=worker)
    code, body = raw(base, f"reimbursements/{rid}/submit", worker, {"version": 1}, "POST")
    assert code == 422 and "bukti" in body["message"], body
    upload(worker, rid, b"bukan gambar", "palsu.jpg", "image/jpeg", status=422)
    upload(worker, rid, png(40, 40), status=422)
    receipt_key = str(uuid.uuid4())
    first = upload(worker, rid, png(seed=1), key=receipt_key)
    assert upload(worker, rid, png(seed=1), key=receipt_key)["id"] == first["id"]
    extra = upload(worker, rid, png(seed=2))
    api(f"reimbursements/{rid}/attachments/{extra['id']}", method="DELETE", status=204, token=worker)
    assert len(api(f"reimbursements/{rid}", token=worker)["attachments"]) == 1
    api(f"reimbursements/{rid}", token=other, status=404)
    api(f"reimbursements/{rid}/attachments/{first['id']}", token=other, status=404)
    api(f"reimbursements/{rid}", token=spv, status=404)  # drafts stay private to the requester
    api(f"reimbursements/{rid}/submit", {"version": 7}, "POST", 409, worker)
    sent = api(f"reimbursements/{rid}/submit", {"version": 1}, "POST", token=worker)
    assert sent["status"] == "Waiting Approval" and sent["status_label"] == "Menunggu persetujuan" and sent["stage"] == "Supervisor"
    assert api(f"reimbursements/{rid}/submit", {"version": 1}, "POST", token=worker)["status"] == "Waiting Approval"  # lost response retry
    assert [e["label"] for e in sent["timeline"]][-1] == "Diajukan"
    assert api(f"reimbursements/{rid}/attachments/{first['id']}", token=spv) == png(seed=1)
    assert any(r["id"] == rid for r in api("reimbursements?view=tasks", token=spv)["data"])
    assert not any(r["id"] == rid for r in api("reimbursements?view=all", token=other)["data"])
    assert api(f"reimbursements/{rid}", token=spv)["account_number"] is None
    assert api(f"reimbursements/{rid}", token=worker)["account_number"] == "1234567890"
    assert api("me", token=spv)["notifications"] >= 1

    # Decisions: out-of-turn, self approval, mandatory notes, revision with a new version.
    api(f"reimbursements/{rid}/decision", {"status": "Disetujui"}, "PUT", 403, hr)
    api(f"reimbursements/{rid}/decision", {"status": "Disetujui"}, "PUT", 403, worker)
    api(f"reimbursements/{rid}/decision", {"status": "Disetujui"}, "PUT", 403, root)
    api(f"reimbursements/{rid}/decision", {"status": "Ditolak"}, "PUT", 422, spv)
    revised = api(f"reimbursements/{rid}/decision", {"status": "Revisi", "notes": "Lampirkan struk tol"}, "PUT", token=spv)
    assert revised["status"] == "Revision Required"
    mine = api(f"reimbursements/{rid}", token=worker)
    assert mine["status_label"] == "Perlu revisi" and mine["version"] == 2 and mine["can"]["submit"]
    upload(worker, rid, png(seed=3))
    api(f"reimbursements/{rid}", {"amount": 400000, "version": 2}, "PUT", token=worker)
    again = api(f"reimbursements/{rid}/submit", {"version": 2}, "POST", token=worker)
    assert again["status"] == "Waiting Approval" and again["approval"]["round"] == 2 and len(again["versions"]) == 2
    api(f"reimbursements/{rid}/decision", {"status": "Disetujui", "approved_amount": 380000}, "PUT", 422, spv)
    assert api(f"reimbursements/{rid}/decision", {"status": "Disetujui", "approved_amount": 380000, "notes": "Parkir tidak termasuk"}, "PUT", token=spv)["stage"] == "Manager"

    # Delegation: an expired delegation is refused, an active one lets the delegate act for the manager.
    yesterday = (today - dt.timedelta(days=1)).isoformat()
    spv2_id = api("me", token=spv2)["account"]["id"]
    api("records/delegations", {"delegate_id": spv2_id, "starts_on": "2026-01-01", "ends_on": yesterday, "active": 1}, token=hr)
    api(f"reimbursements/{rid}/decision", {"status": "Disetujui"}, "PUT", 404, spv2)  # without a valid delegation the request is not even visible
    api("records/delegations", {"delegate_id": spv2_id, "starts_on": today.isoformat(), "ends_on": (today + dt.timedelta(days=3)).isoformat(), "active": 1}, token=hr)
    step = api(f"reimbursements/{rid}/decision", {"status": "Disetujui", "notes": "Atas nama manager"}, "PUT", token=spv2)
    assert step["stage"] == "Finance" and step["approval"]["history"][-1]["delegate"]
    approved = api(f"reimbursements/{rid}/decision", {"status": "Disetujui"}, "PUT", token=fin)
    assert approved["status"] == "Approved" and approved["approved_amount"] == 380000 and approved["status_label"] == "Disetujui"

    # Finance: permission, distinct states, two simultaneous requests produce one payment.
    api(f"reimbursements/{rid}/payment/start", {}, "POST", 403, worker)
    api(f"reimbursements/{rid}/payment/complete", {"paid_on": today.isoformat(), "reference": "TRF-1"}, "POST", 409, fin2)
    results = []
    def start():
        results.append(raw(base, f"reimbursements/{rid}/payment/start", fin2, {}, "POST")[0])
    threads = [threading.Thread(target=start) for _ in range(2)]
    [t.start() for t in threads]; [t.join() for t in threads]
    assert results == [200, 200], results
    assert api(f"reimbursements/{rid}", token=worker)["status_label"] == "Sedang diproses untuk pembayaran"
    results = []
    transfer_proof = png(seed=9)
    def complete():
        results.append(raw(base, f"reimbursements/{rid}/payment/complete", fin2,
                           {"paid_on": today.isoformat(), "reference": "TRF-0001"}, "POST",
                           {"proof": ("transfer.png", transfer_proof, "image/png")})[0])
    threads = [threading.Thread(target=complete) for _ in range(2)]
    [t.start() for t in threads]; [t.join() for t in threads]
    assert sorted(results) == [200, 200], results
    assert api(f"reimbursements/{rid}/payment/proof", token=worker) == transfer_proof
    api(f"reimbursements/{rid}/payment/proof", token=other, status=404)
    api(f"reimbursements/{rid}/payment/complete", {"paid_on": today.isoformat(), "reference": "TRF-0002"}, "POST", 409, fin)
    paid = api(f"reimbursements/{rid}", token=worker)
    assert paid["status"] == "Paid" and paid["status_label"] == "Sudah dibayar" and paid["payment"]["reference"] == "TRF-0001"
    assert [e["label"] for e in paid["timeline"]][-3:] == ["Disetujui", "Masuk proses pembayaran", "Sudah dibayar"]
    assert api(f"reimbursements/{rid}", token=spv)["payment"] is None  # approvers do not see transfer details
    titles = [n["title"] for n in api("notifications", token=worker)["data"]]
    assert any("sudah dibayar" in t for t in titles) and any("perlu revisi" in t for t in titles)
    assert api("reimbursements?view=payments", token=fin2)["meta"]["total"] >= 1
    api("reimbursements?view=payments", token=worker, status=403)

    # Inactive categories stay readable in history and leave the picker.
    api(f"records/reimbursement-categories/{field['id']}", {**field, "max_amount": 1000000, "description": None, "active": 0}, "PUT", token=hr)
    assert not any(c["id"] == field["id"] for c in api("reimbursements/options", token=worker)["categories"])
    history = api(f"reimbursements/{rid}", token=worker)
    assert history["category"] == "Uji lapangan" and history["category_active"] is False
    api(f"records/reimbursement-categories/{field['id']}", method="DELETE", status=204, token=hr)
    assert api(f"reimbursements/{rid}", token=worker)["category"] == "Uji lapangan"

    # Organisation changes affect new requests only: the paid request keeps its snapshot.
    api(f"organization/employees/{nadia}", {"department_id": node["department_id"], "position_id": node["position_id"], "manager_id": boss}, "PUT", token=hr)
    chain = api(f"reimbursements/{rid}", token=worker)["approval"]["organization"]["manager_chain"]
    assert chain[0]["employee_id"] == sinta

    # Category exception without proof, cancellation, and a rule whose required step has no approver.
    quick = api("reimbursements", {"client_uuid": str(uuid.uuid4()), "category_id": phone["id"], "transaction_date": today.isoformat(), "amount": 75000,
                                   "description": "Pulsa koordinasi lapangan", "payment_method": "Tunai"}, token=worker)
    queued = api(f"reimbursements/{quick['id']}/submit", {"version": 1}, "POST", token=worker)
    assert queued["status"] == "Waiting Approval" and queued["approval"]["rule"] == "Standar"
    cancelled = api(f"reimbursements/{quick['id']}/cancel", {"reason": "Salah input"}, "POST", token=worker)
    assert cancelled["status"] == "Cancelled"
    api(f"reimbursements/{quick['id']}/decision", {"status": "Disetujui"}, "PUT", 409, hr)
    blocked = api("reimbursements", {"client_uuid": str(uuid.uuid4()), "category_id": special["id"], "transaction_date": today.isoformat(), "amount": 10000,
                                     "description": "Konfigurasi belum siap", "payment_method": "Tunai"}, token=worker)
    code, body = raw(base, f"reimbursements/{blocked['id']}/submit", worker, {"version": 1}, "POST")
    assert code == 422 and "approver" in body["message"], body
    stuck = api(f"reimbursements/{blocked['id']}", token=worker)
    assert stuck["status"] == "Draft" and stuck["approval"] is None
    api(f"reimbursements/{blocked['id']}", method="DELETE", status=204, token=worker)

    # Self approval through a delegation is refused: the supervisor's own request goes to Raka.
    own = api("reimbursements", {"client_uuid": str(uuid.uuid4()), "category_id": phone["id"], "transaction_date": today.isoformat(), "amount": 50000,
                                 "description": "Pulsa supervisor", "payment_method": "Tunai"}, token=spv)
    own = api(f"reimbursements/{own['id']}/submit", {"version": 1}, "POST", token=spv)
    api("records/delegations", {"delegate_id": api("me", token=spv)["account"]["id"], "starts_on": today.isoformat(), "ends_on": today.isoformat(), "active": 1}, token=hr)
    api(f"reimbursements/{own['id']}/decision", {"status": "Disetujui"}, "PUT", 403, spv)

    # Data scopes: own, team, department, all, with overrides and position roles applied on the next request.
    # Team scope follows the current reporting line; past approvers keep read access through their task.
    assert rid not in {r["id"] for r in api("reimbursements?view=all", token=spv)["data"]}
    assert api(f"reimbursements/{rid}", token=spv)["number"] == paid["number"]
    other_account = api("me", token=other)["account"]["id"]
    menu = next(m for m in api("system/menus") if m["code"] == "reimbursements")
    override = api("system/access-overrides", {"account_id": other_account, "menu_id": menu["id"], "scope": "department", "deny_actions": "create"})["id"]
    assert api("me", token=other)["menus"]["reimbursements"]["scope"] == "department"
    assert any(r["id"] == rid for r in api("reimbursements?view=all", token=other)["data"])
    api("reimbursements", {"client_uuid": str(uuid.uuid4())}, "POST", 403, other)
    produksi = next(d for d in api("records/departments", token=hr) if d["name"] == "Produksi")["id"]
    api(f"organization/employees/{other_id}", {"department_id": produksi, "position_id": node["position_id"], "manager_id": boss}, "PUT", token=hr)
    assert not any(r["id"] == rid for r in api("reimbursements?view=all", token=other)["data"])
    api(f"reimbursements/{rid}", token=other, status=404)
    api(f"system/access-overrides/{override}", method="DELETE", status=204)
    api("pages/reimbursements/output/export", token=other, status=403)
    assert any(row["number"] == paid["number"] for row in api("pages/reimbursements/output/export", token=hr))
    finance_position = api("records/positions", {"code": "FIN-KOOR", "name": "Koordinator keuangan", "active": 1, "role_id": roles["finance-staff"]}, token=root)["id"]
    api(f"organization/employees/{other_id}", {"department_id": produksi, "position_id": finance_position, "manager_id": boss}, "PUT", token=hr)
    assert "pay" in api("me", token=other)["menus"]["reimbursement-payments"]["actions"]
    api(f"organization/employees/{other_id}", {"department_id": produksi, "position_id": node["position_id"], "manager_id": boss}, "PUT", token=hr)
    assert "reimbursement-payments" not in api("me", token=other)["menus"]
    api(f"system/permissions/{roles['finance-staff']}", {"grants": {"reimbursement-payments": {"actions": ["view", "pay"], "scope": "all"}}}, "PUT", 403, hr)

    # Explicit reassignment of a running task is audited.
    pending = api(f"reimbursements/{own['id']}", token=hr)["approval"]
    assert pending["steps"][0]["approvers"][0]["status"] == "Menunggu"
    tx = next(t for t in api("system/inbox") if t["type"] == "reimbursements" and t["record_id"] == own["id"])
    api(f"approval/{tx['id']}/reassign", {"from_account_id": api("me", token=hr)["account"]["id"], "to_account_id": spv2_id, "reason": "Manager cuti"}, "POST")
    assert any(row["action"] == "reassign" for row in api("system/audit"))
    api(f"reimbursements/{own['id']}/decision", {"status": "Disetujui", "notes": "Dialihkan"}, "PUT", token=spv2)

    # Thousands of synthetic employees: branches load on demand and search opens the right path.
    db = os.environ.get("TEA_TEST_DB")
    if db:
        conn = sqlite3.connect(db, timeout=30)
        with conn:
            office = conn.execute("select id from offices order by id limit 1").fetchone()[0]
            top = conn.execute("insert into employees(code,name,department,position,contract_type,contract_start,office_id) values(?,?,?,?,?,?,?)",
                               ("SYN-0", "Direktur Sintetis", "Direksi", "Direktur", "Tetap", "2026-01-01", office)).lastrowid
            managers = []
            for m in range(20):
                managers.append(conn.execute("insert into employees(code,name,department,position,contract_type,contract_start,office_id,manager_id) values(?,?,?,?,?,?,?,?)",
                                             (f"SYN-M{m}", f"Manajer Sintetis {m}", "Produksi", "Manager", "Tetap", "2026-01-01", office, top)).lastrowid)
            rows = [(f"SYN-S{i}", f"Staf Sintetis {i}", "Produksi", "Operator", "Tetap", "2026-01-01", office, managers[i % 20]) for i in range(3000)]
            conn.executemany("insert into employees(code,name,department,position,contract_type,contract_start,office_id,manager_id) values(?,?,?,?,?,?,?,?)", rows)
        conn.close()
        started = time.perf_counter()
        level = api(f"organization/tree?parent={top}", token=hr)
        children = api(f"organization/tree?parent={managers[7]}", token=hr)
        target = api("organization/search?q=" + urllib.parse.quote("Staf Sintetis 2987"), token=hr)
        elapsed = time.perf_counter() - started
        assert level["total"] == 20 and children["total"] == 150 and len(children["nodes"]) == 150
        assert target[0]["path"] == [top, managers[2987 % 20]]
        assert elapsed < 5, elapsed

    # Portal pages render for the roles that own them.
    def browser(email):
        session = urllib.request.build_opener(urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()))
        page = session.open(web + "/login").read().decode()
        csrf = re.search(r'name="_token"\s+value="([^"]+)"', page).group(1)
        session.open(web + "/login", urllib.parse.urlencode({"_token": csrf, "email": email, "password": password}).encode()).read()
        return session
    manager_web = browser("manager@tea.test")
    listing = manager_web.open(web + "/hr/reimbursements?view=all").read().decode()
    assert paid["number"] in listing and "Sudah dibayar" in listing
    detail = manager_web.open(web + f"/hr/reimbursements/{rid}").read().decode()
    assert "Timeline" in detail and "Uji lapangan" in detail and "1234567890" not in detail
    assert "Struktur organisasi" in manager_web.open(web + "/hr/organization").read().decode()
    assert "Kategori reimbursement" in manager_web.open(web + "/hr/reimbursement-categories").read().decode()
    finance_web = browser("fin2@tea.test")
    assert paid["number"] in finance_web.open(web + "/hr/reimbursement-payments").read().decode()
    proof = finance_web.open(web + f"/reimbursement-file/{rid}/{first['id']}")
    assert proof.headers.get_content_type() == "image/png"
    print("PASS: reimbursement draft/submit/retry, receipts, revision, delegation, Finance concurrency, scopes, overrides, position roles, organisation and portal.")
