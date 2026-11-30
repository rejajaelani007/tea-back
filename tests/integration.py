"""Exercise both Laravel apps over loopback with an isolated, disposable SQLite database."""
import base64
import contextlib
import datetime as dt
import http.cookiejar
import json
import os
import re
import secrets
import shutil
import socket
import subprocess
import tempfile
import time
import urllib.error
import urllib.parse
import urllib.request
import uuid
from pathlib import Path

ROOT = Path(__file__).resolve().parents[3]
BACKEND = ROOT / "backend/tea-back"
WEB = ROOT / "frontend/web/tea-front"
PHP = os.environ.get("PHP_BINARY") or str(ROOT / ".local/php83/php.exe" if (ROOT / ".local/php83/php.exe").exists() else shutil.which("php"))
JPEG = base64.b64decode("/9j/4AAQSkZJRgABAQAAAQABAAD/2wBDAAgGBgcGBQgHBwcJCQgKDBQNDAsLDBkSEw8UHRofHh0aHBwgJC4nICIsIxwcKDcpLDAxNDQ0Hyc5PTgyPC4zNDL/2wBDAQkJCQwLDBgNDRgyIRwhMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjL/wAARCAAIAAgDASIAAhEBAxEB/8QAHwAAAQUBAQEBAQEAAAAAAAAAAAECAwQFBgcICQoL/8QAtRAAAgEDAwIEAwUFBAQAAAF9AQIDAAQRBRIhMUEGE1FhByJxFDKBkaEII0KxwRVS0fAkM2JyggkKFhcYGRolJicoKSo0NTY3ODk6Q0RFRkdISUpTVFVWV1hZWmNkZWZnaGlqc3R1dnd4eXqDhIWGh4iJipKTlJWWl5iZmqKjpKWmp6ipqrKztLW2t7i5usLDxMXGx8jJytLT1NXW19jZ2uHi4+Tl5ufo6erx8vP09fb3+Pn6/8QAHwEAAwEBAQEBAQEBAQAAAAAAAAECAwQFBgcICQoL/8QAtREAAgECBAQDBAcFBAQAAQJ3AAECAxEEBSExBhJBUQdhcRMiMoEIFEKRobHBCSMzUvAVYnLRChYkNOEl8RcYGRomJygpKjU2Nzg5OkNERUZHSElKU1RVVldYWVpjZGVmZ2hpanN0dXZ3eHl6goOEhYaHiImKkpOUlZaXmJmaoqOkpaanqKmqsrO0tba3uLm6wsPExcbHyMnK0tPU1dbX2Nna4uPk5ebn6Onq8vP09fb3+Pn6/9oADAMBAAIRAxEAPwDiqKKK+aPjz//Z")


@contextlib.contextmanager
def server(project, env):
    with socket.socket() as sock:
        sock.bind(("127.0.0.1", 0))
        port = sock.getsockname()[1]
    router = project / "vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php"
    base = f"http://127.0.0.1:{port}"
    proc = subprocess.Popen([PHP, "-S", f"127.0.0.1:{port}", str(router)], cwd=project/"public",
                            env={**env, "APP_URL":base}, stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
    try:
        for _ in range(80):
            try:
                with urllib.request.urlopen(base+"/up", timeout=1) as r:
                    if r.status == 200:
                        break
            except OSError:
                if proc.poll() is not None:
                    raise RuntimeError("Server stopped at startup")
                time.sleep(.1)
        else:
            raise RuntimeError("Laravel health check failed")
        yield base
    finally:
        proc.terminate()
        proc.wait(timeout=5)


def call(base, path, token=None, data=None, method=None, status=200, photo=False):
    headers = {"Accept":"application/json"}
    if token:
        headers["Authorization"] = "Bearer "+token
    body = None
    if photo:
        boundary = uuid.uuid4().hex
        fields = [f'--{boundary}\r\nContent-Disposition: form-data; name="{k}"\r\n\r\n{v}\r\n'.encode() for k,v in data.items()]
        fields.append(f'--{boundary}\r\nContent-Disposition: form-data; name="photo"; filename="selfie.jpg"\r\nContent-Type: image/jpeg\r\n\r\n'.encode()+JPEG+f'\r\n--{boundary}--\r\n'.encode())
        body = b"".join(fields)
        headers["Content-Type"] = "multipart/form-data; boundary="+boundary
    elif data is not None:
        body = json.dumps(data).encode()
        headers["Content-Type"] = "application/json"
    req = urllib.request.Request(base+"/api/v1/"+path, data=body, method=method, headers=headers)
    try:
        result = urllib.request.urlopen(req, timeout=25)
    except urllib.error.HTTPError as error:
        result = error
    with result:
        raw = result.read()
        assert result.status == status, (path,result.status, status, raw[:400] if result.status >= 400 else "unexpected success")
        if status >= 400 or not raw:
            return None
        return json.loads(raw) if result.headers.get_content_type()=="application/json" else raw


def flows(base, web, password):
    call(base,"me",status=401)
    worker, manager = [call(base,"login",data={"email":role+"@tea.test","password":password})["token"] for role in ["employee","manager"]]
    call(base,"employees",worker,status=403)
    employee = call(base,"me",worker)["employee"]["id"]
    record = {"name":"Sari Uji","code":"T-003","department":"Produksi","position":"Analis","contract_type":"PKWT","contract_start":"2026-01-01"}
    call(base,"employees",manager,record,status=422)
    record["contract_end"]="2027-12-31"
    third = call(base,"employees",manager,record)["id"]
    record["position"]="Analis senior"
    assert call(base,"employees/"+str(third),manager,record,"PUT")["position"]==record["position"]
    shift = call(base,"attendance/context",worker)["shift"]
    assert shift and call(base,"shifts?mine=1",worker)
    call(base,"shifts",manager,{"employee_id":third,"work_date":shift["work_date"],"label":"Malam","start_time":"22:00","end_time":"06:00"})
    payload={"client_uuid":str(uuid.uuid4()),"kind":"in","shift_id":shift["id"],"latitude":-7.182431,"longitude":107.569842,
             "accuracy_m":6,"captured_at":dt.datetime.now(dt.timezone.utc).isoformat(timespec="milliseconds").replace("+00:00","Z")}
    call(base,"attendance",worker,{**payload,"latitude":0},status=422,photo=True)
    first=call(base,"attendance",worker,payload,photo=True)
    assert dt.datetime.fromisoformat(first["captured_at"].replace("Z","+00:00")) == dt.datetime.fromisoformat(payload["captured_at"].replace("Z","+00:00"))
    assert first["latitude"] == payload["latitude"] and first["longitude"] == payload["longitude"]
    assert call(base,"attendance",worker,payload,photo=True)["id"]==first["id"]
    call(base,"attendance",worker,{**payload,"accuracy_m":7},status=409,photo=True)
    assert call(base,f"attendance/{first['id']}/photo",worker)==JPEG
    assert call(base,"attendance/context",worker)["next_kind"]=="out"
    out=call(base,"attendance",worker,{**payload,"client_uuid":str(uuid.uuid4()),"kind":"out"},photo=True)
    assert out["kind"]=="out" and call(base,"attendance/context",worker)["next_kind"] is None
    leave={"type":"Cuti tahunan","start_date":"2027-01-14","end_date":"2027-01-15","reason":"Keluarga"}
    req=call(base,"leave",worker,leave)
    call(base,"leave",worker,leave,status=409)
    decision="leave/"+str(req["id"])
    call(base,decision,worker,{"status":"Disetujui"},"PATCH",403)
    assert call(base,decision,manager,{"status":"Disetujui"},"PATCH")["status"]=="Disetujui"
    slip={"employee_id":employee,"period":"2026-11","base_pay":5000000,"allowance":500000,"deduction":100000}
    assert call(base,"payroll",manager,slip)["net_pay"]==5400000
    call(base,"payroll",manager,slip,status=409)
    call(base,"payroll",manager,{**slip,"employee_id":third})
    assert len(call(base,"payroll",worker))==1
    candidate=call(base,"recruitment",manager,{"name":"Kandidat Uji","position":"Analis"})
    assert call(base,"recruitment/"+str(candidate["id"]),manager,{"from":"Lamaran"},"PATCH")["stage"]=="Seleksi"
    review={"employee_id":employee,"indicator":"Ketepatan","target":95,"actual":90,"unit":"%","feedback":"Evaluasi uji","period":"2026-11"}
    call(base,"performance",manager,review)
    assert call(base,"performance",worker)[0]["feedback"]==review["feedback"]

    browser=urllib.request.build_opener(urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()))
    page=browser.open(web+"/login").read().decode()
    csrf=re.search(r'name="_token"\s+value="([^"]+)"',page).group(1)
    login=urllib.parse.urlencode({"_token":csrf,"email":"manager@tea.test","password":password}).encode()
    with browser.open(web+"/login",login) as r:
        dashboard = r.read().decode()
        assert "Tren kehadiran" in dashboard and "Perlu persetujuan" in dashboard
    assert "Sari Uji" in browser.open(web+"/hr/employees").read().decode()
    for module, marker in [("attendance","Lihat selfie"),("leave","Disetujui"),("payroll","5.400.000"),("recruitment","Kandidat Uji"),("performance","Evaluasi uji"),("shifts","Malam")]:
        assert marker in browser.open(web+"/hr/"+module).read().decode(), module
    page = browser.open(web+"/hr/recruitment").read().decode()
    csrf = re.search(r'name="_token"\s+value="([^"]+)"',page).group(1)
    form = urllib.parse.urlencode({"_token":csrf,"name":"Kandidat Web","position":"Operasional"}).encode()
    assert "Kandidat Web" in browser.open(web+"/hr/recruitment",form).read().decode()
    assert any(c["name"]=="Kandidat Web" for c in call(base,"recruitment",manager))
    call(base,"logout",worker,{},status=204)
    call(base,"me",worker,status=401)


if __name__=="__main__":
    with tempfile.TemporaryDirectory(prefix="tea-hris-test-") as tmp:
        db=Path(tmp)/"test.sqlite"
        db.touch()
        password=secrets.token_urlsafe(20)
        env={**os.environ,"APP_ENV":"testing","APP_DEBUG":"false","APP_KEY":"base64:"+base64.b64encode(os.urandom(32)).decode(),
             "DB_CONNECTION":"sqlite","DB_DATABASE":str(db),"CACHE_STORE":"array","SESSION_DRIVER":"file","LOG_CHANNEL":"single",
             "ENTERPRISE_ADMIN_PASSWORD":password,"HRIS_DEMO_PASSWORD":password,"HRIS_OFFICE_LAT":"-7.182431","HRIS_OFFICE_LNG":"107.569842","HRIS_OFFICE_RADIUS":"100"}
        subprocess.run([PHP,"artisan","migrate","--seed","--force"],cwd=BACKEND,env=env,check=True)
        with server(BACKEND,env) as api_url, server(WEB,{**env,"HRIS_API_URL":api_url+"/api/v1"}) as web_url:
            flows(api_url,web_url,password)
            from enterprise import run
            run(call,api_url,web_url,password)
            from offices import run as offices
            offices(call,api_url,web_url,password)
            from manufacturing import run as manufacturing
            manufacturing(call,api_url,web_url,password)
            os.environ["TEA_TEST_DB"]=str(db)
            from reimbursement import run as reimbursement
            reimbursement(call,api_url,web_url,password)
            from leave_balances import run as leave_balances
            leave_balances(call,api_url,web_url,password)
        print("PASS: 7 modules, roles, private photo, replay, GPS validation, payroll, leave approval, reimbursement, organisation, API + Blade sessions.")
