<?php include 'includes/header.php'; ?>
<div class="d-flex justify-content-between align-items-center flex-wrap gap-2 pt-3 pb-2 mb-3 border-bottom"><div><h1 class="h2 mb-1">پیش‌فاکتور و درخواست موجودی</h1><div class="text-muted small">پیش‌فاکتورهای روزانه از درخواست‌های کالا جدا نگهداری می‌شوند.</div></div><button class="btn btn-outline-secondary" id="btnNew">مورد جدید</button></div>
<div class="alert alert-info py-2">ذخیره پیش‌فاکتور یا درخواست موجودی به‌تنهایی سفارش حسابداری یا کسر موجودی ایجاد نمی‌کند. فقط پیش‌فاکتورهای روزانه را می‌توان از این صفحه گروهی نهایی کرد.</div>
<div class="card shadow-sm mb-4" id="preinvoiceEditorCard"><div class="card-header fw-bold">اطلاعات پیش‌فاکتور</div><div class="card-body">
<div class="row g-3 mb-3"><div class="col-md-4"><label class="form-label" for="customerName">نام مشتری (اختیاری برای پیش‌فاکتور روزانه)</label><input class="form-control" id="customerName" maxlength="255" placeholder="برای پیش‌فاکتور روزانه لازم نیست"></div><div class="col-md-4"><label class="form-label" for="customerPhone">شماره تلفن</label><input class="form-control" id="customerPhone" maxlength="64" inputmode="tel" placeholder="برای درخواست موجودی الزامی است"></div><div class="col-md-4"><label class="form-label" for="description">توضیحات</label><input class="form-control" id="description"></div></div><div class="form-check form-switch mb-3"><input class="form-check-input" type="checkbox" role="switch" id="isDailyPreinvoice" checked><label class="form-check-label fw-semibold" for="isDailyPreinvoice">پیش‌فاکتور روزانه (در جمع روز و نهایی‌سازی گروهی قرار بگیرد)</label><div class="form-text">اگر کالا موجود نیست و می‌خواهید بعداً با مشتری تماس بگیرید، تیک را بردارید؛ شماره تلفن در این حالت الزامی است.</div></div><hr>
<h6>افزودن کالا</h6><div class="row g-2 align-items-end"><div class="col-lg-5 col-md-6"><div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-1"><label class="form-label small mb-0" for="productSearch">جستجوی کالا (نام یا SKU)</label><div class="form-check form-switch mb-0"><input class="form-check-input" type="checkbox" role="switch" id="onlyAvailableProducts" checked><label class="form-check-label small" for="onlyAvailableProducts">فقط کالاهای موجود</label></div></div><div class="position-relative"><input class="form-control" id="productSearch" autocomplete="off" placeholder="حداقل ۳ حرف"><div class="list-group position-absolute start-0 w-100 mt-1 d-none shadow overflow-auto" id="productSelect" role="listbox" aria-label="نتایج جستجوی کالا" style="z-index:1050;max-height:360px"></div></div></div><div class="col-6 col-lg-1 col-md-2"><label class="form-label small" for="qty">تعداد</label><input class="form-control" id="qty" type="number" min="1" step="1" value="1"></div><div class="col-6 col-lg-3 col-md-4"><label class="form-label small" for="price">قیمت واحد (تومان)</label><input class="form-control money-input" id="price" inputmode="numeric" placeholder="۱٬۲۵۰٬۰۰۰"><div class="alert alert-warning py-1 px-2 small mt-1 mb-0 d-none" id="priceWarning" role="status" aria-live="polite">بررسی مجدد قیمت</div></div><div class="col-lg-2 col-md-6"><label class="form-label small" for="warehouse">انبار</label><select class="form-select" id="warehouse"></select></div><div class="col-lg-1 col-md-6"><button class="btn btn-success w-100" id="btnAdd">+</button></div></div>
<div class="table-responsive mt-4"><table class="table table-sm table-bordered align-middle"><thead class="table-light"><tr><th>کالا</th><th>انبار</th><th>تعداد</th><th style="min-width:180px">قیمت واحد (تومان)</th><th>جمع (تومان)</th><th>حذف</th></tr></thead><tbody id="cart"><tr><td colspan="6" class="text-center text-muted">هنوز کالایی اضافه نشده است.</td></tr></tbody><tfoot><tr><th colspan="4" class="text-end">جمع پیش‌فاکتور</th><th colspan="2" id="cartTotal">۰ تومان</th></tr></tfoot></table></div>
<div class="d-flex flex-wrap gap-2 justify-content-end"><button class="btn btn-outline-secondary" id="btnClear">پاک‌کردن فرم</button><button class="btn btn-primary" id="btnSave">اضافه شدن به فاکتور امروز</button></div><div class="small text-muted mt-2" id="editorStatus"></div></div></div>
<div class="card shadow-sm mb-4"><div class="card-header d-flex justify-content-between align-items-center flex-wrap gap-2"><strong id="listTitle">پیش‌فاکتورهای امروز <span id="dateLabel" class="text-muted small"></span></strong><button class="btn btn-sm btn-outline-primary" id="btnRefresh">به‌روزرسانی</button></div><div class="card-body"><div class="d-flex flex-wrap gap-2 mb-3"><button class="btn btn-sm btn-primary" id="viewDaily">پیش‌فاکتورهای روزانه</button><button class="btn btn-sm btn-outline-primary" id="viewRequests">درخواست‌های موجودی</button></div><div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3"><label class="form-check"><input class="form-check-input" type="checkbox" id="selectAll"> انتخاب همه</label><strong id="selectedTotalWrap">جمع انتخاب‌شده: <span id="selectedTotal">۰ تومان</span></strong></div><div class="table-responsive"><table class="table table-hover align-middle"><thead class="table-light"><tr><th>انتخاب</th><th>مشتری / توضیحات</th><th>اقلام</th><th>مبلغ کل</th><th>آخرین تغییر</th><th>عملیات</th></tr></thead><tbody id="list"><tr><td colspan="6" class="text-center">در حال بارگذاری...</td></tr></tbody></table></div><div class="row g-2 align-items-end mt-3" id="finalizeNameWrap"><div class="col-md-5"><label class="form-label fw-semibold" for="finalizeCustomerName">نامی که فاکتور نهایی با آن ثبت شود</label><input class="form-control" id="finalizeCustomerName" maxlength="255" placeholder="نام مشتری یا عنوان تجمیعی"></div><div class="col d-flex justify-content-end flex-wrap gap-2"><button class="btn btn-danger" id="btnDeleteSelected">حذف انتخاب‌شده‌ها</button><button class="btn btn-warning" id="btnFinalize">نهایی‌سازی گروهی</button></div></div>
<div class="card border-primary shadow-sm mb-4 d-none" id="finalizePreview">
 <div class="card-header fw-bold">بازبینی فاکتور نهایی — قبل از ثبت</div>
 <div class="card-body">
  <div class="row g-2 mb-3">
   <div class="col-md-4"><span class="text-muted">نام فاکتور:</span> <strong id="previewCustomer"></strong></div>
   <div class="col-md-4"><span class="text-muted">تعداد پیش‌فاکتور:</span> <strong id="previewCount"></strong></div>
   <div class="col-md-4"><span class="text-muted">تعداد ردیف کالا:</span> <strong id="previewLineCount"></strong></div>
  </div>
  <div class="alert alert-warning py-2">این فاکتور هنوز ثبت نشده است. تمام اقلام زیر را بررسی کنید؛ با زدن «تأیید و ثبت نهایی»، سفارش‌ها ثبت می‌شوند و ممکن است موجودی انبار فیزیکی کسر شود.</div>
  <div class="table-responsive"><table class="table table-sm table-bordered align-middle">
   <thead class="table-light"><tr><th>#</th><th>کالا / SKU</th><th>انبار</th><th>تعداد</th><th>قیمت واحد (تومان)</th><th>جمع ردیف (تومان)</th></tr></thead>
   <tbody id="previewItems"></tbody>
   <tfoot><tr><th colspan="5" class="text-end">جمع کل فاکتور</th><th id="previewTotal">۰ تومان</th></tr></tfoot>
  </table></div>
  <div class="d-flex justify-content-between flex-wrap gap-2">
   <button class="btn btn-outline-secondary" id="btnBackPreview">بازگشت و اصلاح انتخاب‌ها</button>
   <button class="btn btn-success" id="btnConfirmFinalize">تأیید و ثبت نهایی</button>
  </div>
  <div class="small text-muted mt-2" id="previewStatus"></div>
 </div>
</div>
<div class="small text-muted mt-2" id="listHelp">فقط پیش‌فاکتورهای روزانه در این فهرست و در عملیات نهایی‌سازی قرار می‌گیرند.</div></div></div>
<style>
/* Keep the active product search above the daily preinvoice card below it, without covering the fixed navbar. */
#preinvoiceEditorCard.product-search-layer-open{position:relative;z-index:1025}
#productSelect{z-index:1026 !important}
</style>
<script>
(function(){
'use strict';
const API='/daily_preinvoices.php', $=id=>document.getElementById(id);
let warehouses=[],product=null,searchResults=[],items=[],records=[],editId=null,timer=null,busy=false,currentView='daily',editRecordType='daily_preinvoice',pendingFinalize=null;
const digit={'۰':'0','۱':'1','۲':'2','۳':'3','۴':'4','۵':'5','۶':'6','۷':'7','۸':'8','۹':'9','٠':'0','١':'1','٢':'2','٣':'3','٤':'4','٥':'5','٦':'6','٧':'7','٨':'8','٩':'9'};
function ascii(v){return String(v??'').replace(/[۰-۹٠-٩]/g,c=>digit[c]);}
function num(v){return Number(ascii(v).replace(/[^0-9]/g,''))||0;}
function fmt(v){return new Intl.NumberFormat('fa-IR',{maximumFractionDigits:0}).format(Math.round(Number(v)||0));}
function updatePriceWarning(){const warning=$('priceWarning');if(!warning)return;const text=$('price').value.trim();const defaultPrice=Number(product?.base_selling_price)||0;const enteredPrice=num($('price').value);const suspicious=!!product&&defaultPrice>0&&text!==''&&enteredPrice<=defaultPrice/10;warning.classList.toggle('d-none',!suspicious);}
function total(arr){return (arr||[]).reduce((s,i)=>s+(Number(i.quantity)||0)*(Number(i.price)||0),0);}
function esc(v){return String(v??'').replace(/[&<>"']/g,c=>({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));}
function whName(id){return warehouses.find(w=>String(w.id)===String(id))?.name||'انبار نامشخص';}
function setSearchDropdown(open){const list=$('productSelect');if(!list)return;list.classList.toggle('d-none',!open);$('preinvoiceEditorCard')?.classList.toggle('product-search-layer-open',open);}
async function post(data){const r=await api_post_js(API,data);if(data.action!=='finalize'&&(!r||r.success===false))throw new Error(r?.message||'عملیات ناموفق بود.');return r;}
function clear(){editId=null;editRecordType=currentView==='stock_requests'?'stock_request':'daily_preinvoice';product=null;searchResults=[];items=[];$('customerName').value='';$('customerPhone').value='';$('description').value='';$('isDailyPreinvoice').checked=currentView==='daily';$('productSearch').value='';$('qty').value='1';$('price').value='';updatePriceWarning();setSearchDropdown(false);$('btnSave').textContent=$('isDailyPreinvoice').checked?'ذخیره پیش‌فاکتور':'ثبت درخواست موجودی';$('editorStatus').textContent='';renderCart();}
async function loadWarehouses(){const d=await api_get_js('/warehouses.php');warehouses=Array.isArray(d)?d:[];$('warehouse').innerHTML='';warehouses.forEach(w=>{const o=document.createElement('option');o.value=w.id;o.textContent=w.name+(w.is_linked_to_accounting?'':' (مجازی)');$('warehouse').appendChild(o);});const p=warehouses.find(w=>String(w.name||'').includes('پژواک'));if(p)$('warehouse').value=p.id;else if(warehouses.length)console.warn('انبار پژواک پیدا نشد.');}
async function search(q){
 try{
  const stockFilter=$('onlyAvailableProducts').checked?'&in_stock_only=1':'';
  const d=await api_get_js('/variants.php?search='+encodeURIComponent(q)+'&limit=20'+stockFilter);
  const list=$('productSelect');
  list.innerHTML='';
  searchResults=Array.isArray(d)?d:[];
  if(!searchResults.length){setSearchDropdown(false);return;}
  searchResults.forEach((p,index)=>{
   const option=document.createElement('button');
   option.type='button';
   option.className='list-group-item list-group-item-action text-start py-2';
   option.setAttribute('role','option');
   option.setAttribute('aria-selected','false');
   option.dataset.index=String(index);

   const title=document.createElement('div');
   title.className='fw-semibold text-dark';
   title.textContent=p.full_name||'نام کالا ثبت نشده';
   option.appendChild(title);

   const stockWrap=document.createElement('div');
   stockWrap.className='d-flex flex-wrap gap-2 mt-1 small';
   let inventory=[];
   try{
    inventory=Array.isArray(p.inventory)?p.inventory:JSON.parse(p.inventory||'[]');
   }catch(_e){inventory=[];}
   const stockByWarehouse=new Map();
   if(Array.isArray(inventory)){
    inventory.forEach(stock=>{
     if(stock&&stock.warehouse_id!==null&&stock.warehouse_id!==undefined){
      stockByWarehouse.set(String(stock.warehouse_id),Number(stock.quantity)||0);
     }
    });
   }
   if(warehouses.length){
    warehouses.forEach(w=>{
     const quantity=stockByWarehouse.get(String(w.id))??0;
     const stockLabel=document.createElement('span');
     stockLabel.className=quantity>0?'text-dark fw-semibold':'text-secondary';
     stockLabel.textContent=w.name+': '+fmt(quantity);
     stockWrap.appendChild(stockLabel);
    });
   }else{
    const unavailable=document.createElement('span');
    unavailable.className='text-secondary';
    unavailable.textContent='موجودی انبار در دسترس نیست';
    stockWrap.appendChild(unavailable);
   }
   option.appendChild(stockWrap);
   option.addEventListener('click',()=>choose(index));
   list.appendChild(option);
  });
  setSearchDropdown(true);
 }catch(e){
  setSearchDropdown(false);
  $('editorStatus').textContent='خطا در جستجو: '+e.message;
 }
}
function choose(index){
 const selected=searchResults[index];
 if(!selected)return;
 product=selected;
 $('productSearch').value=product.full_name||'';
 $('price').value=fmt(product.base_selling_price||0);
 setSearchDropdown(false);
 updatePriceWarning();
 $('price').focus();
 $('price').select();
}
function moveResultFocus(step){
 const list=$('productSelect');
 const options=Array.from(list.querySelectorAll('[data-index]'));
 if(!options.length)return;
 const current=options.findIndex(option=>option.classList.contains('active'));
 const next=current<0?(step>0?0:options.length-1):(current+step+options.length)%options.length;
 options.forEach((option,index)=>{
  const active=index===next;
  option.classList.toggle('active',active);
  option.setAttribute('aria-selected',active?'true':'false');
 });
 options[next].scrollIntoView({block:'nearest'});
}
function renderCart(){const body=$('cart');body.innerHTML='';if(!items.length){body.innerHTML='<tr><td colspan="6" class="text-center text-muted">هنوز کالایی اضافه نشده است.</td></tr>';$('cartTotal').textContent=fmt(0)+' تومان';return;}items.forEach((it,i)=>{const tr=document.createElement('tr');tr.innerHTML='<td>'+esc(it.name)+'<br><small class="text-muted">'+esc(it.sku)+'</small></td><td>'+esc(it.warehouse_name||whName(it.warehouse_id))+'</td><td><input class="form-control form-control-sm qty-edit" data-i="'+i+'" type="number" min="1" value="'+it.quantity+'"></td><td><input class="form-control form-control-sm price-edit" data-i="'+i+'" inputmode="numeric" value="'+fmt(it.price)+'"></td><td class="line-total">'+fmt(it.quantity*it.price)+'</td><td><button class="btn btn-sm btn-outline-danger remove" data-i="'+i+'">حذف</button></td>';body.appendChild(tr);});body.querySelectorAll('.price-edit').forEach(el=>{el.addEventListener('input',()=>{items[+el.dataset.i].price=num(el.value);updateTotals();});el.addEventListener('blur',()=>{el.value=fmt(num(el.value));});});body.querySelectorAll('.qty-edit').forEach(el=>el.addEventListener('input',()=>{items[+el.dataset.i].quantity=Math.max(1,parseInt(el.value,10)||1);updateTotals();}));body.querySelectorAll('.remove').forEach(el=>el.addEventListener('click',()=>{items.splice(+el.dataset.i,1);renderCart();}));updateTotals();}
function updateTotals(){let sum=0;$('cart').querySelectorAll('tr').forEach((tr,i)=>{if(!items[i])return;const n=items[i].quantity*items[i].price;sum+=n;const cell=tr.querySelector('.line-total');if(cell)cell.textContent=fmt(n);});$('cartTotal').textContent=fmt(sum)+' تومان';}
function add(){if(!product)return alert('ابتدا یک کالا انتخاب کنید.');const q=parseInt($('qty').value,10),p=num($('price').value),w=Number($('warehouse').value);if(!Number.isInteger(q)||q<1)return alert('تعداد نامعتبر است.');if(!w)return alert('انبار انتخاب نشده است.');items.push({sku:product.sku,name:product.full_name||product.sku,quantity:q,price:p,warehouse_id:w,warehouse_name:whName(w)});product=null;$('productSearch').value='';$('price').value='';$('qty').value='1';updatePriceWarning();renderCart();$('productSearch').focus();}
function selected(){return Array.from(document.querySelectorAll('.precheck:checked')).map(x=>x.value);}
function updateSelected(){const ids=selected();$('selectedTotal').textContent=fmt(records.filter(r=>ids.includes(r.id)).reduce((s,r)=>s+total(r.items),0))+' تومان';}
function renderList(){const body=$('list');body.innerHTML='';const isRequests=currentView==='stock_requests';$('listTitle').innerHTML=(isRequests?'درخواست‌های باز موجودی':'پیش‌فاکتورهای امروز')+' <span id="dateLabel" class="text-muted small">'+(isRequests?'':esc(records[0]?.business_date||new Date().toLocaleDateString('fa-IR')) )+'</span>';$('viewDaily').className='btn btn-sm '+(!isRequests?'btn-primary':'btn-outline-primary');$('viewRequests').className='btn btn-sm '+(isRequests?'btn-primary':'btn-outline-primary');$('selectedTotalWrap').classList.toggle('d-none',isRequests);$('btnFinalize').classList.toggle('d-none',isRequests);$('finalizeNameWrap').classList.toggle('d-none',isRequests);$('btnDeleteSelected').textContent=isRequests?'حذف درخواست‌های انتخاب‌شده':'حذف انتخاب‌شده‌ها';$('listHelp').textContent=isRequests?'درخواست‌ها در جمع پیش‌فاکتور روزانه و نهایی‌سازی گروهی شرکت نمی‌کنند. وضعیت «موجود شد» فعلاً دستی ثبت می‌شود؛ اتصال به تشخیص خودکار موجودی در مرحله بعد انجام می‌شود.':'فقط پیش‌فاکتورهای روز جاری در جمع و نهایی‌سازی گروهی قرار می‌گیرند.';if(!records.length){body.innerHTML='<tr><td colspan="6" class="text-center text-muted">'+(isRequests?'درخواست بازی ثبت نشده است.':'امروز پیش‌فاکتوری ثبت نشده است.')+'</td></tr>';updateSelected();return;}records.forEach(r=>{const tr=document.createElement('tr'),time=r.updated_at?new Date(r.updated_at.replace(' ','T')).toLocaleString('fa-IR',{hour:'2-digit',minute:'2-digit',month:'2-digit',day:'2-digit'}):'—';if(isRequests&&r.request_status==='available')tr.classList.add('table-success');const statusLabels={waiting_stock:'در انتظار موجودی',available:'موجود شد',contacted:'تماس گرفته شد',completed:'خاتمه‌یافته',cancelled:'لغوشده'};const statusHtml=isRequests?'<small class="d-block mt-1 fw-semibold">'+esc(statusLabels[r.request_status]||'در انتظار موجودی')+'</small>':'';const phoneHtml=r.customer_phone?'<small class="d-block text-muted">'+esc(r.customer_phone)+'</small>':'';const statusButton=isRequests?'<select class="form-select form-select-sm request-status mt-1" data-id="'+esc(r.id)+'"><option value="waiting_stock" '+(r.request_status==='waiting_stock'?'selected':'')+'>در انتظار موجودی</option><option value="available" '+(r.request_status==='available'?'selected':'')+'>موجود شد</option><option value="contacted" '+(r.request_status==='contacted'?'selected':'')+'>تماس گرفته شد</option><option value="completed" '+(r.request_status==='completed'?'selected':'')+'>خاتمه‌یافته</option><option value="cancelled" '+(r.request_status==='cancelled'?'selected':'')+'>لغو درخواست</option></select>':'';tr.innerHTML='<td><input class="form-check-input precheck" type="checkbox" value="'+esc(r.id)+'"></td><td><strong>'+esc(r.customer_name||'بدون نام')+'</strong>'+phoneHtml+statusHtml+'<small class="d-block text-muted">'+esc(r.description||'')+'</small></td><td>'+r.items.length+' قلم'+(r.business_date&&isRequests?'<small class="d-block text-muted">ثبت: '+esc(r.business_date)+'</small>':'')+'</td><td>'+fmt(total(r.items))+'</td><td>'+time+'</td><td><button class="btn btn-sm btn-outline-primary edit" data-id="'+esc(r.id)+'">ویرایش</button> <button class="btn btn-sm btn-outline-danger del" data-id="'+esc(r.id)+'">حذف</button>'+statusButton+'</td>';body.appendChild(tr);});body.querySelectorAll('.precheck').forEach(x=>x.addEventListener('change',updateSelected));body.querySelectorAll('.edit').forEach(x=>x.addEventListener('click',()=>edit(x.dataset.id)));body.querySelectorAll('.del').forEach(x=>x.addEventListener('click',()=>deleteOne(x.dataset.id)));body.querySelectorAll('.request-status').forEach(x=>x.addEventListener('change',async()=>{try{await post({action:'set_request_status',id:x.dataset.id,request_status:x.value});await load();}catch(e){alert('تغییر وضعیت انجام نشد: '+e.message);await load();}}));$('selectAll').checked=false;updateSelected();}
async function load(){try{const r=await api_get_js(API+'?view='+encodeURIComponent(currentView));if(!r||r.success===false)throw new Error(r?.message||'خطا');records=r.data||[];renderList();}catch(e){$('list').innerHTML='<tr><td colspan="6" class="text-danger">خطا در دریافت فهرست: '+esc(e.message)+'</td></tr>';}}
function edit(id){const r=records.find(x=>x.id===id);if(!r)return;editId=id;editRecordType=r.record_type||(currentView==='stock_requests'?'stock_request':'daily_preinvoice');$('customerName').value=r.customer_name||'';$('customerPhone').value=r.customer_phone||'';$('description').value=r.description||'';$('isDailyPreinvoice').checked=editRecordType==='daily_preinvoice';items=r.items.map(i=>({...i,warehouse_name:whName(i.warehouse_id)}));product=null;$('btnSave').textContent='ذخیره تغییرات';$('editorStatus').textContent='در حال ویرایش مورد انتخاب‌شده.';renderCart();window.scrollTo({top:0,behavior:'smooth'});}
async function save(){if(busy)return;if(!items.length)return alert('حداقل یک کالا اضافه کنید.');const recordType=$('isDailyPreinvoice').checked?'daily_preinvoice':'stock_request';if(recordType==='stock_request'&&!$('customerPhone').value.trim())return alert('برای درخواست موجودی، شماره تلفن مشتری را وارد کنید.');busy=true;$('btnSave').disabled=true;try{await post({action:'save',id:editId||('pre_'+Date.now()+'_'+Math.random().toString(36).slice(2,9)),record_type:recordType,customer_name:$('customerName').value.trim(),customer_phone:$('customerPhone').value.trim(),description:$('description').value.trim(),items:items.map(i=>({sku:i.sku,name:i.name,quantity:+i.quantity,price:num(i.price),warehouse_id:+i.warehouse_id}))});currentView=recordType==='stock_request'?'stock_requests':'daily';clear();await load();}catch(e){alert('ذخیره ناموفق بود: '+e.message);}finally{busy=false;$('btnSave').disabled=false;}}
async function deleteOne(id){if(!confirm('این پیش‌فاکتور حذف شود؟'))return;try{await post({action:'delete',id});if(editId===id)clear();await load();}catch(e){alert(e.message);}}
async function deleteSelected(){const ids=selected();if(!ids.length)return alert('پیش‌فاکتورها را انتخاب کنید.');if(!confirm(ids.length+' پیش‌فاکتور حذف شود؟'))return;for(const id of ids){try{await post({action:'delete',id});}catch(e){alert('حذف '+id+' ناموفق بود: '+e.message);}}await load();}
function showFinalizePreview(){
 if(currentView!=='daily')return alert('درخواست‌های موجودی قابل نهایی‌سازی گروهی نیستند.');
 const ids=selected();
 if(!ids.length)return alert('پیش‌فاکتورها را انتخاب کنید.');
 const customerName=$('finalizeCustomerName').value.trim();
 if(!customerName){$('finalizeCustomerName').focus();return alert('نام فاکتور نهایی را وارد کنید.');}
 const selectedRecords=records.filter(r=>ids.includes(r.id));
 if(selectedRecords.length!==ids.length)return alert('فهرست تغییر کرده است؛ ابتدا فهرست را به‌روزرسانی کنید و دوباره انتخاب کنید.');
 const previewItems=[];
 selectedRecords.forEach(r=>(r.items||[]).forEach(it=>previewItems.push({
  source_id:r.id, name:it.name||it.full_name||it.sku||'کالای بدون نام', sku:it.sku||'—',
  warehouse_id:it.warehouse_id, warehouse_name:it.warehouse_name||whName(it.warehouse_id),
  quantity:Number(it.quantity)||0, price:Number(it.price)||0
 })));
 if(!previewItems.length)return alert('در پیش‌فاکتورهای انتخاب‌شده کالایی وجود ندارد.');
 if(previewItems.some(it=>it.quantity<1||it.price<0||!it.warehouse_id))return alert('یکی از اقلام تعداد، قیمت یا انبار نامعتبر دارد. پیش‌فاکتور را اصلاح کنید.');
 pendingFinalize={ids,customerName,items:previewItems};
 $('previewCustomer').textContent=customerName;
 $('previewCount').textContent=fmt(ids.length);
 $('previewLineCount').textContent=fmt(previewItems.length);
 const body=$('previewItems');body.innerHTML='';
 previewItems.forEach((it,i)=>{
  const tr=document.createElement('tr');
  tr.innerHTML='<td>'+fmt(i+1)+'</td><td><strong>'+esc(it.name)+'</strong><br><small class="text-muted">'+esc(it.sku)+'</small></td><td>'+esc(it.warehouse_name)+'</td><td>'+fmt(it.quantity)+'</td><td>'+fmt(it.price)+'</td><td>'+fmt(it.quantity*it.price)+'</td>';
  body.appendChild(tr);
 });
 $('previewTotal').textContent=fmt(previewItems.reduce((s,it)=>s+it.quantity*it.price,0))+' تومان';
 $('previewStatus').textContent='';
 $('finalizePreview').classList.remove('d-none');
 $('btnConfirmFinalize').disabled=false;
 $('finalizePreview').scrollIntoView({behavior:'smooth',block:'start'});
}
async function confirmFinalize(){
 if(busy||!pendingFinalize)return;
 const pending=pendingFinalize;
 if(!confirm('فاکتور با '+fmt(pending.items.length)+' ردیف کالا و جمع '+$('previewTotal').textContent+' با نام «'+pending.customerName+'» ثبت نهایی شود؟'))return;
 busy=true;$('btnConfirmFinalize').disabled=true;$('btnBackPreview').disabled=true;
 $('previewStatus').textContent='در حال ثبت فاکتور؛ صفحه را نبندید.';
 try{
  const r=await post({action:'finalize',ids:pending.ids,customer_name:pending.customerName});
  if(!r||r.success===false)throw new Error(r?.message||'نهایی‌سازی انجام نشد.');
  $('previewStatus').textContent=(r.message||'فاکتور ثبت شد.')+' شماره فاکتور(ها): '+(r.order_ids||[]).join(', ');
  alert((r.message||'فاکتور ثبت شد.')+'\\nشماره فاکتور(ها): '+(r.order_ids||[]).join(', ')+'\\n'+((r.messages||[]).join('\\n')));
  pendingFinalize=null;$('finalizePreview').classList.add('d-none');$('finalizeCustomerName').value='';
  await load();
 }catch(e){
  alert('نهایی‌سازی ناموفق بود: '+e.message+'\\nوضعیت فاکتورها را تازه‌سازی کنید؛ اگر فاکتور ساخته شده باشد، دوباره آن را نهایی نکنید تا بررسی شود.');
  await load();
 }finally{busy=false;$('btnConfirmFinalize').disabled=false;$('btnBackPreview').disabled=false;}
}
document.addEventListener('DOMContentLoaded',async()=>{$('btnNew').addEventListener('click',clear);$('viewDaily').addEventListener('click',async()=>{currentView='daily';await load();});$('viewRequests').addEventListener('click',async()=>{currentView='stock_requests';await load();});$('btnClear').addEventListener('click',clear);$('btnAdd').addEventListener('click',add);$('btnSave').addEventListener('click',save);$('btnRefresh').addEventListener('click',load);$('btnDeleteSelected').addEventListener('click',deleteSelected);$('btnFinalize').addEventListener('click',showFinalizePreview);$('btnConfirmFinalize').addEventListener('click',confirmFinalize);$('btnBackPreview').addEventListener('click',()=>{$('finalizePreview').classList.add('d-none');pendingFinalize=null;$('finalizeNameWrap').scrollIntoView({behavior:'smooth',block:'center'});});$('isDailyPreinvoice').addEventListener('change',function(){$('btnSave').textContent=this.checked?'ذخیره پیش‌فاکتور':'ثبت درخواست موجودی';});$('selectAll').addEventListener('change',function(){document.querySelectorAll('.precheck').forEach(x=>x.checked=this.checked);updateSelected();});$('productSearch').addEventListener('input',function(){if(product){product=null;$('price').value='';}clearTimeout(timer);const q=this.value.trim();if(q.length<3){searchResults=[];setSearchDropdown(false);return;}timer=setTimeout(()=>search(q),350);});$('onlyAvailableProducts').addEventListener('change',function(){const q=$('productSearch').value.trim();if(q.length>=3)search(q);});$('productSearch').addEventListener('keydown',e=>{if(e.key==='ArrowDown'&&!$('productSelect').classList.contains('d-none')){e.preventDefault();moveResultFocus(1);return;}if(e.key==='ArrowUp'&&!$('productSelect').classList.contains('d-none')){e.preventDefault();moveResultFocus(-1);return;}if(e.key==='Enter'){e.preventDefault();const active=$('productSelect').querySelector('[data-index].active');if(active)choose(Number(active.dataset.index));else if(searchResults.length)choose(0);}if(e.key==='Escape')setSearchDropdown(false);});$('price').addEventListener('input',updatePriceWarning);$('price').addEventListener('keydown',function(e){if(e.key==='Enter'){e.preventDefault();add();}});$('price').addEventListener('blur',function(){if(this.value.trim())this.value=fmt(num(this.value));updatePriceWarning();});try{await loadWarehouses();}catch(e){alert('بارگذاری انبارها ناموفق بود: '+e.message);}await load();});
})();
</script>
<?php include 'includes/footer.php'; ?>
