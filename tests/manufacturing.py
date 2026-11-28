"""Exercise project books via the same API and portal used by the clients."""
import base64
import datetime as dt
import http.cookiejar
import re
import urllib.parse
import urllib.request


def run(call, base, web, password):
    from integration import JPEG
    def login(email):
        return call(base, "login", data={"email":email,"password":password})["token"]
    root=login("superadmin@tea.test")
    worker=login("employee@tea.test")
    manager=login("manager@tea.test")
    def get(path, token=root):
        return call(base,path,token)
    def post(key, **data):
        return call(base,"erp/"+key,root,data)
    roles={row["code"]:row["id"] for row in get("system/roles")}
    for role in ["warehouse-manager","finance-manager"]:
        call(base,"system/users",root,{"name":"Petugas "+role,"email":role+"-rc@tea.test","role_id":roles[role],"active":1,"password":password})
    buyer=login("warehouse-manager-rc@tea.test")
    finance=login("finance-manager-rc@tea.test")
    today=dt.date.today().isoformat()
    tech=get("me",worker)["employee"]["id"]
    boss=get("me",manager)["employee"]["id"]
    categories={c["name"]:c["id"] for c in get("erp/categories")}
    warehouse=post("warehouses",name="Gudang RC",code="G-RC",address="Pabrik")["id"]
    def item(code,name,kind):
        return post("products",name=name,code=code,category_id=categories[kind],unit="unit")["id"]
    fg=item("FG-RC","Roller conveyor","Produk jadi")
    motor=item("CP-02","Gearmotor","Komponen")
    panel=item("CP-03","Panel kontrol","Komponen")
    customer=post("customers",code="K-SG",name="PT Kemasan Sagara",contact="Rina")["id"]
    site=post("sites",customer_id=customer,name="Pabrik Cikarang",address="Cikarang",contact="Rina")["id"]
    order=post("sales-orders",reference="SO-RC",customer_id=customer,product_id=fg,quantity=10,unit_price=20000000,work_date=today)["id"]
    for product,price in [(motor,2000000),(panel,10000000)]:
        post("bom-lines",finished_id=fg,revision="R1",product_id=product,specification="Uji RC",quantity=1,unit_price=price)
    opening=[]
    for code,name,kind,units,cost in [
        ("RM-01","Profil baja","Bahan baku",4,150000),("CP-01","Roller","Komponen",10,120000),
        ("HP-01","Kit pengikat","Bahan habis pakai",1,100000),("RM-02","Kabel daya","Bahan baku",5,20000)]:
        component=item(code,name,kind)
        post("bom-lines",finished_id=fg,revision="R1",product_id=component,specification=name,quantity=units,unit_price=cost)
        post("adjustments",product_id=component,warehouse_id=warehouse,quantity=units*10,reason="Persediaan awal")
        opening.append((component,units*10))
    project=post("projects",reference="RC-01",name="Pemasangan roller conveyor",sales_order_id=order,site_id=site,revision="R1",warehouse_id=warehouse,manager_id=boss)["id"]
    card=lambda:get(f"erp/cards/projects/{project}")
    assert sorted(line["shortage"] for line in card()["needs"])==[0,0,0,0,10,10]
    po_ids=[]
    for i,(product,price,first_qty) in enumerate([(motor,2000000,6),(panel,10000000,10)]):
        vendor=post("suppliers",code=f"V-RC{i}",name=f"Vendor RC {i}",contact="Operasional")["id"]
        pr=post("purchase-requests",product_id=product,quantity=10,reason="RC-01")["id"]
        task=next(t for t in get("system/inbox",buyer) if t["type"]=="purchase-requests" and t["record_id"]==pr)
        call(base,f"approval/{task['id']}",buyer,{"status":"Disetujui"},"PUT")
        offer=post("offers",product_id=product,supplier_id=vendor,purchase_unit="pak",conversion=2,unit_price=2*price,lead_days=7)["id"]
        po=post("purchase-orders",reference=f"PO-RC{i}",purchase_request_id=pr,supplier_id=vendor,offer_id=offer,work_date=today)
        assert po["unit_price"]==price and po["conversion"]==2
        po_ids.append(po["id"])
        post("project-orders",project_id=project,purchase_order_id=po["id"])
        def cash(kind,amount,reference):
            post("vendor-ledger",purchase_order_id=po["id"],reference=reference,work_date=today,kind=kind,amount=amount)
        def receive(qty,suffix):
            post("deliveries",purchase_order_id=po["id"],quantity=qty,work_date=today,reference="SJ"+suffix)
            for kind in ["Diterima","Lolos inspeksi"]:
                post("receipts",purchase_order_id=po["id"],warehouse_id=warehouse,quantity=qty,work_date=today,kind=kind,reference=kind+suffix)
        if i==0: cash("Uang muka",20000000,"DP-M")
        receive(first_qty,str(i))
        cash("Tagihan",first_qty*price,f"INV-{i}")
        if i==0:
            state=get(f"erp/cards/suppliers/{vendor}")["orders"][0]
            assert (state["awaiting"],state["advance_balance"],state["payable"])==(4,8000000,0)
            receive(4,"SISA")
            cash("Tagihan",8000000,"INV-SISA")
        else:
            cash("Pelunasan",30000000,"PAY-P")
            post("vendor-terms",purchase_order_id=po["id"],amount=30000000,due_date=today,name="Termin pertama")
            post("vendor-terms",purchase_order_id=po["id"],amount=70000000,due_date=today,name="Pelunasan")
            state=get(f"erp/cards/suppliers/{vendor}")["orders"][0]
            assert state["accepted"]==10 and state["payable"]==70000000
            assert [term["remaining"] for term in state["due_dates"]]==[0,70000000]
        post("issues",project_id=project,product_id=product,quantity=10,reference=f"MAT-{i}",work_date=today)
    for comp,qty in opening:
        post("issues",project_id=project,product_id=comp,quantity=qty,reference=f"BOM-{comp}",work_date=today)
    assert card()["materials"]==140000000
    terms=[post("contract-terms",project_id=project,name=trigger,trigger_stage=trigger,percent=pct,due_date=today)["id"]
           for trigger,pct in [("Kontrak",30),("Pengiriman",40),("Serah terima",30)]]
    def customer_cash(i,kind,amount):
        post("customer-ledger",term_id=terms[i],reference=f"{kind}-{i}",kind=kind,amount=amount,work_date=today)
    customer_cash(0,"Faktur",60000000)
    customer_cash(0,"Pembayaran",60000000)
    call(base,"erp/customer-ledger",root,{"term_id":terms[2],"reference":"PREMATURE","kind":"Faktur","amount":1,"work_date":today},status=422)
    for i,name in enumerate(["Perakitan","Pengiriman","Pemasangan","Uji fungsi","Serah terima"]):
        stage=post("stages",project_id=project,name=name,target_date=today,employee_id=boss)["id"]
        post("completions",stage_id=stage,reference=f"DONE-{i}",work_date=today,evidence=f"Bukti RC-{i}")
        if name=="Pengiriman":
            customer_cash(1,"Faktur",80000000)
            customer_cash(1,"Pembayaran",80000000)
        if name=="Pemasangan": assert card()["sales"]["not_due"]==60000000
    customer_cash(2,"Faktur",60000000)
    assert card()["sales"]["receivable"]==60000000
    customer_cash(2,"Pembayaran",60000000)
    ar=get(f"erp/cards/customers/{customer}")["contracts"][0]
    assert ar["paid"]==200000000 and ar["receivable"]==0
    assignment=post("assignments",project_id=project,employee_id=tech,reference="PEN-01",work_date=today,advance=500000)["id"]
    own=get("field/assignments",worker)
    policies={p["name"]:p["id"] for p in own["policies"]}
    rows=[{"work_date":today,"policy_id":policies[k],"amount":n,"description":k,"photo":base64.b64encode(JPEG).decode()} for k,n in [("Transportasi",220000),("Tol",80000),("Parkir",20000),("Makan",80000),("Penginapan",250000)]]
    claim=call(base,"field/claims",worker,{"assignment_id":assignment,"lines":rows})["id"]
    call(base,"field/claims",worker,{"assignment_id":assignment,"lines":rows},status=409)
    path=f"field/claims/{claim}"
    call(base,path,worker,{"action":"approve"},status=403)
    call(base,path,manager,{"action":"approve","approved":650000})
    call(base,path,finance,{"action":"verify"})
    call(base,path,finance,{"action":"pay","paid_on":today})
    report=get("field/assignments",worker)["claims"][0]
    assert (report["approved"],report["settlement"],report["paid_on"])==(650000,150000,today)
    assert card()["approved"]==650000
    assert card()["materials"]+card()["approved"]==140650000
    asset=post("assets",code="AL-01",name="Mesin bor",location="Gudang",amount=2000000,acquired_on=today)["id"]
    for kind,location in [("Pinjam","Pabrik Cikarang"),("Kembali","Gudang")]:
        post("tool-movements",reference="AL-"+kind,asset_id=asset,project_id=project,employee_id=tech,kind=kind,location=location,work_date=today)
        asset_row=next(a for a in get("pages/assets")["rows"] if a["id"]==asset)
        assert asset_row["location"]==location and bool(asset_row["holder"])==(kind=="Pinjam")
    assert card()["materials"]==140000000
    call(base,"erp/customer-ledger",root,{"term_id":terms[2],"reference":"EXCESS","kind":"Pembayaran","amount":25000,"work_date":today})
    assert card()["sales"]["refund_due"]==25000
    customer_cash(2,"Refund keluar",25000)
    assert card()["sales"]["refund_due"]==0

    browser=urllib.request.build_opener(urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()))
    html=browser.open(web+"/login").read().decode()
    csrf=re.search(r'name="_token"\s+value="([^"]+)"',html).group(1)
    browser.open(web+"/login",urllib.parse.urlencode({"_token":csrf,"email":"superadmin@tea.test","password":password}).encode()).read()
    for path,marker in [(f"/erp/projects/{project}","650.000"),(f"/erp/suppliers/{vendor}","70.000.000"),(f"/erp/customers/{customer}","200.000.000"),("/erp/claims","150.000"),("/profile","superadmin@tea.test"),("/information","Informasi aplikasi")]:
        with browser.open(web+path) as response:
            html=response.read().decode()
            assert marker in html,(path,response.geturl(),re.findall(r"<title>(.*?)</title>|Rp[0-9.]+",html)[:2],re.findall(r"Rp[0-9.]+",html)[:18])
    call(base,"me",worker,{"name":"Teknisi RC","email":"employee@tea.test","role_id":1},"PUT",204)
    assert get("me",worker)["account"]["name"]=="Teknisi RC" and not get("me",worker)["account"]["root"]
    print("PASS: BOM, stok, 10/6/4, utang 70 juta, 30/40/30, biaya 650 ribu, saldo teknisi 150 ribu, kartu dan profil.")
