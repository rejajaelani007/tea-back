"""Offices as attendance points: CRUD, employee assignment, shared shift templates and attendance windows."""
import datetime as dt
import http.cookiejar
import re
import urllib.parse
import urllib.request
import uuid

WIB = dt.timezone(dt.timedelta(hours=7))  # Asia/Jakarta has no daylight saving time.


def run(call, base, web, password):
    def login(email):
        return call(base,"login",data={"email":email,"password":password})["token"]
    root, manager, worker = login("superadmin@tea.test"), login("manager@tea.test"), login("employee@tea.test")
    def api(path,data=None,method=None,status=200,token=manager):
        return call(base,path,token,data,method,status)
    def hhmm(moment):
        return moment.strftime("%H:%M")
    def punch(token,shift,kind,lat,lng,status=200):
        payload={"client_uuid":str(uuid.uuid4()),"kind":kind,"shift_id":shift,"latitude":lat,"longitude":lng,"accuracy_m":5,
                 "captured_at":dt.datetime.now(dt.timezone.utc).isoformat(timespec="milliseconds").replace("+00:00","Z")}
        return call(base,"attendance",token,payload,status=status,photo=True)

    # The migration turns the configured office into the first record and assigns existing employees.
    offices=api("records/offices")
    first=next(o for o in offices if o["code"]=="KTR-001")
    assert first["employee_count"]>=2 and first["radius_m"]==100
    api("records/offices",status=403,token=worker)
    assert api("me",token=worker)["office"]["name"]==first["name"]
    page=api("pages/offices")
    assert "work_days" not in page["fields"] and "radius_m" not in page["fields"] and page["rows"]

    far={"code":"KTR-JKT","name":"Kantor Jakarta","address":"Jakarta","latitude":-6.2,"longitude":106.816666,"radius_m":150,"active":1}
    api("records/offices",{**far,"code":"KTR-001"},status=422)
    now=dt.datetime.now(WIB)
    every_day=[1,2,3,4,5,6,7]
    # Closed window: opens later today before noon, already over after noon. Both stay within today.
    closed=({"start_time":hhmm(now+dt.timedelta(hours=3)),"end_time":hhmm(now+dt.timedelta(hours=4))} if now.hour<12
            else {"start_time":hhmm(now-dt.timedelta(hours=3)),"end_time":hhmm(now-dt.timedelta(hours=1))})
    jakarta=api("records/offices",far)
    policy={"name":"Shift lokasi","radius_m":150,**closed,"work_days":every_day,"clock_in_early":60,"clock_out_late":30}
    api("records/shift-templates",{**policy,"radius_m":5},status=422)
    api("records/shift-templates",{**policy,"work_days":[]},status=422)
    template=api("records/shift-templates",policy)
    assert template["work_days"]=="1,2,3,4,5,6,7"
    spare=api("records/offices",{**far,"code":"KTR-TMP","name":"Kantor sementara"})

    # A new employee placed in Jakarta, with an account for the mobile app.
    person=api("employees",{"name":"Dewi Lokasi","code":"T-OFC","department":"Operasional","position":"Staf","contract_type":"Tetap",
                            "contract_start":"2026-01-01","office_id":jakarta["id"],"shift_template_id":template["id"]})
    assert person["office_id"]==jakarta["id"]
    roles={r["code"]:r["id"] for r in api("system/roles",token=root)}
    api("system/users",{"email":"dewi@tea.test","name":"Dewi","role_id":roles["employee"],"employee_id":person["id"],"active":1,"password":password},token=root)
    dewi=login("dewi@tea.test")
    me=api("me",token=dewi)
    assert me["office"]["code"]=="KTR-JKT" and me["office"]["work_days"]==every_day

    roster=api("shifts")
    assert any(row["employee_id"]==person["id"] and row["shift_template_id"]==template["id"] and row["work_date"]==now.date().isoformat() for row in roster)
    # Without a dated override the assigned template becomes today's shift, but the window is closed.
    context=api("attendance/context",token=dewi)
    shift=context["shift"]
    assert shift and shift["label"]=="Shift lokasi" and shift["start_time"]==closed["start_time"], context
    assert context["next_kind"] is None and ("dibuka" in context["notice"] or "berakhir" in context["notice"]), context
    punch(dewi,shift["id"],"in",far["latitude"],far["longitude"],status=422)

    # Changing the master shift moves the generated shift and opens the window.
    start=max(now-dt.timedelta(hours=1),now.replace(hour=0,minute=0))
    end=min(now+dt.timedelta(hours=1),now.replace(hour=23,minute=59))
    api(f"records/shift-templates/{template['id']}",{**policy,"start_time":hhmm(start),"end_time":hhmm(end),"work_days":every_day,
                                             "clock_in_early":30,"clock_out_late":30},"PUT")
    context=api("attendance/context",token=dewi)
    assert context["shift"]["id"]==shift["id"] and context["shift"]["start_time"]==hhmm(start), context
    assert context["next_kind"]=="in" and not context["notice"], context

    # The employee's shift decides the radius around the assigned office: Pangalengan coordinates are rejected in Jakarta.
    punch(dewi,shift["id"],"in",-7.182431,107.569842,status=422)
    receipt=punch(dewi,shift["id"],"in",far["latitude"]+0.0005,far["longitude"])
    assert receipt["office_id"]==jakarta["id"]
    assert api("attendance/context",token=dewi)["next_kind"]=="out"
    report=api("pages/attendance")["rows"]
    assert any(r.get("office_name")=="Kantor Jakarta" for r in report)
    # A shift with punches keeps its hours when the office changes again.
    api(f"records/shift-templates/{template['id']}",{**policy,"start_time":"05:00","end_time":"06:00","work_days":every_day},"PUT")
    assert api("attendance/context",token=dewi)["shift"]["start_time"]==hhmm(start)

    # Offices in use cannot be deleted, unused ones can. Inactive offices block attendance.
    api(f"records/offices/{jakarta['id']}",method="DELETE",status=409)
    api(f"records/offices/{spare['id']}",method="DELETE",status=204)
    api(f"records/offices/{jakarta['id']}",{**far,"active":0},"PUT")
    assert "nonaktif" in api("attendance/context",token=dewi)["notice"]
    api(f"records/offices/{jakarta['id']}",{**far,"active":1},"PUT")

    # Moving an employee to another office through the directory.
    api(f"employees/{person['id']}",{**{k:person[k] for k in ("name","code","department","position","contract_type","contract_start")},
                                     "office_id":first["id"]},"PUT")
    assert api("me",token=dewi)["office"]["code"]=="KTR-001"
    users=api("system/users",token=root)
    assert next(u for u in users if u["email"]=="dewi@tea.test")["office_name"]==first["name"]

    # Web portal: office menu, form fields and the office column in the directory.
    browser=urllib.request.build_opener(urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()))
    login_page=browser.open(web+"/login").read().decode()
    csrf=re.search(r'name="_token"\s+value="([^"]+)"',login_page).group(1)
    browser.open(web+"/login",urllib.parse.urlencode({"_token":csrf,"email":"manager@tea.test","password":password}).encode()).read()
    html=browser.open(web+"/hr/offices").read().decode()
    assert "Kantor &amp; lokasi presensi" in html and "Kantor Jakarta" in html and 'data-geo="latitude"' in html and 'name="work_days[]"' not in html
    csrf=re.search(r'name="_token"\s+value="([^"]+)"',html).group(1)
    form=urllib.parse.urlencode([("_token",csrf),("code","KTR-WEB"),("name","Kantor Web"),("address",""),("latitude","-6.9"),
                                 ("longitude","107.6"),("active","1")]).encode()
    assert "Kantor Web" in browser.open(web+"/manage/offices",form).read().decode()
    assert any(o["code"]=="KTR-WEB" and o["work_days"] is None for o in api("records/offices"))
    directory=browser.open(web+"/hr/employees").read().decode()
    assert 'name="office_id"' in directory and "Kantor Jakarta" in directory and 'name="shift_template_id"' in directory
    html=browser.open(web+"/hr/shift-templates").read().decode()
    assert 'name="radius_m"' in html and 'name="work_days[]"' in html
    print("PASS: offices, assignment, shared master hours, attendance windows, shift radius and web forms.")
