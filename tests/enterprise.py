"""Enterprise workflows against the disposable servers created by integration.py."""
import http.cookiejar
import re
import urllib.parse
import urllib.request


def run(call, base, web, password):
    def login(email):
        return call(base,"login",data={"email":email,"password":password})["token"]
    root=login("superadmin@tea.test")
    manager=login("manager@tea.test")
    worker=login("employee@tea.test")
    def api(path,data=None,method=None,status=200,token=root):
        return call(base,path,token,data,method,status)
    def account(role,email):
        data={"email":email,"name":"Akun uji","role_id":role,"active":1,"password":password}
        return api("system/users",data)["id"], data
    def grants(role,values):
        api(f"system/permissions/{role}",{"grants":{k:{"actions":v} for k,v in values.items()}},"PUT")
    me=api("me")
    assert me["account"]["root"] and "journal" in me["menus"]
    roles={r["code"]:r["id"] for r in api("system/roles")}
    role=api("system/roles",{"name":"Tim uji"})["id"]
    api(f"system/roles/{role}",{"name":"Tim uji operasional"},"PUT")
    operator, fields=account(role,"operator@tea.test")
    token=login(fields["email"])
    api("records/categories",status=403,token=token)
    grants(role,{"categories":["view","create"],"personal":["view"]})
    assert set(api("me",token=token)["menus"])=={"personal","categories"}
    category=api("records/categories",{"name":"Teh"},token=token)["id"]
    api(f"records/categories/{category}",{"name":"Perubahan"},"PUT",403,token)
    api("employees",status=403,token=token)
    api("pages/categories/output/export",status=403,token=token)
    menu=next(m for m in api("system/menus") if m["code"]=="categories")
    api(f"system/menus/{menu['id']}",{**menu,"enabled":0},"PUT")
    api("records/categories",status=403,token=token)
    api(f"system/menus/{menu['id']}",{**menu,"enabled":1},"PUT")
    api("system/users",status=403,token=manager)
    own=me["account"]["id"]
    api(f"system/users/{own}",method="DELETE",status=409)
    api(f"system/users/{own}",{"name":"Root","role_id":roles["superadmin"],"email":"superadmin@tea.test","active":0},"PUT",409)
    api(f"system/permissions/{role}",{"grants":{"categories":{"actions":["delete"]}}},"PUT",422)
    assert "categories" in api("me",token=token)["menus"]
    product=api("records/products",{"code":"TEA-1","name":"Teh hijau","unit":"kg","category_id":category})["id"]
    warehouses=[api("records/warehouses",{"code":x,"name":x,"address":"Bandung"})["id"] for x in ("Barat","Timur")]
    line={"warehouse_id":warehouses[0],"product_id":product,"quantity":10,"reason":"Saldo awal"}
    api("records/adjustments",line)
    api("records/transfers",{**line,"destination_id":warehouses[1],"quantity":11},status=409)
    assert api("erp/transfers")==[]
    api("records/transfers",{**line,"destination_id":warehouses[1],"quantity":4})
    api("records/counts",{**line,"quantity":5})
    assert {r["warehouse"]:r["quantity"] for r in api("records/stock")}=={"Barat":5,"Timur":4}
    wf={w["type"]:w for w in api("system/workflows")}
    finance_id,_=account(roles["finance-manager"],"finance@tea.test")
    finance=login("finance@tea.test")
    manager_id=api("me",token=manager)["account"]["id"]
    # First level requires both named users, second level accepts any finance manager.
    api("system/workflows/"+str(wf["leave"]["id"]),{"type":"leave","enabled":1,"steps":[
        {"mode":"all","users":[manager_id,own]},{"mode":"any","roles":[roles["finance-manager"]]}]},"PUT")
    finance_grants=next(r["grants"] for r in api("system/permissions") if r["id"]==roles["finance-manager"])
    finance_grants["leave"]={"actions":["view","approve","reject"],"all":False}
    api(f"system/permissions/{roles['finance-manager']}",{"grants":finance_grants},"PUT")
    leave=api("leave",{"type":"Izin pribadi","start_date":"2028-02-01","end_date":"2028-02-02","reason":"Acara keluarga"},token=worker)
    tx=next(t for t in api("system/inbox") if t["type"]=="leave" and t["record_id"]==leave["id"])
    path="approval/"+str(tx["id"])
    assert api("me",token=manager)["notifications"]>=1
    api(path,{"status":"Disetujui"},"PUT",403,finance)
    assert api(path,{"status":"Disetujui","notes":"Diperiksa"},"PUT",token=manager)["level"]==1
    api(path,{"status":"Disetujui"},"PUT",409,manager)
    assert api(path,{"status":"Disetujui"},"PUT")["level"]==2
    assert api("me",token=finance)["notifications"]==1
    assert api(path,{"status":"Ditolak","notes":"Jadwal berubah"},"PUT",token=finance)["status"]=="Ditolak"
    assert next(r for r in api("leave",token=worker) if r["id"]==leave["id"])["status"]=="Ditolak"
    wid,_=account(roles["warehouse-manager"],"warehouse@tea.test")
    warehouse=login("warehouse@tea.test")
    api("payroll",token=warehouse,status=403)
    pr=api("records/purchase-requests",{"product_id":product,"quantity":4,"reason":"Pesanan pelanggan"},token=root)
    pt=next(t for t in api("system/inbox",token=warehouse) if t["type"]=="purchase-requests" and t["record_id"]==pr["id"])
    api("approval/"+str(pt["id"]),{"status":"Disetujui"},"PUT",token=warehouse)
    supplier=api("records/suppliers",{"code":"P1","name":"Pemasok","contact":"Bandung"})["id"]
    order=api("records/purchase-orders",{"reference":"PO01","purchase_request_id":pr["id"],"supplier_id":supplier,"unit_price":100,"work_date":"2027-01-01"})
    assert order["supplier_id"]==supplier
    customer=api("records/customers",{"code":"C1","name":"Pelanggan","contact":"Garut"})["id"]
    assert api("records/sales-orders",{"reference":"SO01","customer_id":customer,"product_id":product,"quantity":2,"unit_price":300,"work_date":"2027-01-02"})["quantity"]==2
    asset=api("records/assets",{"code":"A1","name":"Mesin","acquired_on":"2027-01-02","location":"Pabrik","amount":2000000})
    assert api("records/assets")[0]["id"]==asset["id"]
    journal={"reference":"JV1","debit_account":"Kas","credit_account":"Penjualan","amount":100000,"work_date":"2027-01-03","description":"Penjualan tunai"}
    api("records/journal",{**journal,"credit_account":"Kas"},status=422)
    api("records/journal",journal)
    api("records/journal/1",method="DELETE",status=409)
    shifts=api("shifts?mine=1",token=worker)
    correction=api("records/corrections",{"shift_id":shifts[0]["id"],"kind":"in","requested_at":shifts[0]["work_date"]+"T07:04","reason":"GPS gagal"},token=worker)
    ct=next(t for t in api("system/inbox",token=manager) if t["type"]=="corrections" and t["record_id"]==correction["id"])
    api("approval/"+str(ct["id"]),{"status":"Disetujui"},"PUT",token=manager)
    assert api("records/corrections",token=worker)[0]["status"]=="Disetujui"
    assert any(r["source"]=="Koreksi #"+str(correction["id"]) for r in api("pages/attendance")["rows"])
    # A delegated user administrator can manage unprivileged accounts, never a superior role.
    registrar=api("system/roles",{"name":"Petugas akun"})["id"]
    grants(registrar,{"users":["view","create","edit","delete"]})
    clerk_id,_=account(registrar,"clerk@tea.test")
    clerk=login("clerk@tea.test")
    blank=api("system/roles",{"name":"Tanpa akses"})["id"]
    basic=api("system/users",{**fields,"role_id":blank,"email":"basic@tea.test"},token=clerk)
    api("system/users",{**fields,"role_id":roles["superadmin"],"email":"invalid@tea.test"},token=clerk,status=403)
    api(f"system/users/{own}",{"name":"Root","email":"superadmin@tea.test","role_id":roles["superadmin"],"active":1,"password":password+"!!"},"PUT",403,clerk)
    api("system/users/"+str(basic["id"]),method="DELETE",token=clerk,status=204)
    # Creating a shift must not confer the edit permission on a pre-existing assignment.
    api(f"system/permissions/{role}",{"grants":{"shifts":{"actions":["view","create"],"all":True}}},"PUT")
    existing_shift=api("shifts",token=token)[0]
    api("shifts",{**existing_shift,"label":"Tidak boleh berubah"},token=token,status=403)
    # Session invalidation, user deletion and role links.
    api(f"system/users/{operator}",{**fields,"active":0},"PUT")
    api("me",token=token,status=401)
    api(f"system/users/{operator}",{**fields,"active":1,"password":password+"X"},"PUT")
    call(base,"login",data={"email":fields["email"],"password":password},status=401)
    assert call(base,"login",data={"email":fields["email"],"password":password+"X"})["token"]
    api(f"system/users/{operator}",method="DELETE",status=204)
    vacant=api("system/roles",{"name":"Role sementara"})["id"]
    api(f"system/roles/{vacant}",method="DELETE",status=204)
    key=api("system/settings",{"key":"regional_office","value":"Bandung","enabled":1})["id"]
    assert next(s for s in api("system/settings") if s["id"]==key)["value"]=="Bandung"
    api(f"system/settings/{key}",{"key":"regional_office","value":"Garut","enabled":0},"PUT")
    assert not next(s for s in api("system/settings") if s["id"]==key)["enabled"]
    api(f"system/settings/{key}",method="DELETE",status=204)
    temp=api("records/categories",{"name":"Sementara"})["id"]
    api("records/categories/"+str(temp),{"name":"Arsip"},"PUT")
    api("records/categories/"+str(temp),method="DELETE",status=204)
    api("records/categories/"+str(category),method="DELETE",status=409)
    assert api("system/audit") and all(r["email"]=="manager@tea.test" for r in api("system/activity",token=manager))

    def web_session(email):
        browser=urllib.request.build_opener(urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()))
        html=browser.open(web+"/login").read().decode()
        csrf=re.search(r'name="_token"\s+value="([^"]+)"',html).group(1)
        browser.open(web+"/login",urllib.parse.urlencode({"_token":csrf,"email":email,"password":password}).encode()).read()
        return browser
    browser=web_session("superadmin@tea.test")
    for menu, config in me["menus"].items():
        url="/hr" if menu=="dashboard" else ("/erp/" if config["section"]=="ERP" else "/hr/")+menu
        try:
            page=browser.open(web+url)
        except Exception as exc:
            raise AssertionError(f"Web menu {url}") from exc
        assert page.status==200,menu
    html=browser.open(web+"/hr/users").read().decode()
    assert "superadmin@tea.test" in html and 'class="edit-drawer"' in html
    csrf=re.search(r'name="_token"\s+value="([^"]+)"',html).group(1)
    def web_post(path,data):
        return browser.open(web+path,urllib.parse.urlencode({"_token":csrf,**data}).encode()).read().decode()
    assert "CRUD web" in web_post("/manage/roles",{"_drawer":"baru","name":"CRUD web"})
    webrole=next(r["id"] for r in api("system/roles") if r["name"]=="CRUD web")
    assert "Role web diubah" in web_post(f"/manage/roles/{webrole}",{"_drawer":f"edit-{webrole}","name":"Role web diubah"})
    web_post(f"/hr/roles/{webrole}/delete",{})
    assert not any(r["id"]==webrole for r in api("system/roles"))
    csv=browser.open(web+"/hr/users/output/export").read().decode()
    assert "superadmin@tea.test" in csv and "password" not in csv
    assert "Cetak dokumen" in browser.open(web+"/hr/products/output/print").read().decode()
    restricted=web_session("warehouse@tea.test")
    html=restricted.open(web+"/erp/products").read().decode()
    assert 'href="/hr/payroll"' not in html and 'href="/erp/warehouses"' in html
    print("PASS: Superadmin, RBAC, permission/menu revocation, CRUD, reset, audit, settings, 3 approval types, stock and every web menu.")

