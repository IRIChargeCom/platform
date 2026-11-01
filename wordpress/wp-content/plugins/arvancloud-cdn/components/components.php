<div class="wrap ar-wrap">
    <h1><?php esc_html_e('Components', 'arvancloud-cdn'); ?></h1>
    <?php require_once( ACCDN_PLUGIN_ROOT . 'admin/views/components/header.php' ) ?>
    <br>
    <div class="arvan-wrapper">
        <div class="arvan-wrapper-card">
            <p>
                Components go here
                <div>
                    <button class="btn btn--primary btn--small">دکمه</button>
                    <button class="btn btn--primary btn--medium">دکمه</button>
                    <button class="btn btn--primary btn--large">دکمه</button>
                    <button class="btn btn--primary btn--large loading">دکمه</button>
                    <button class="btn btn--primary btn--large" disabled>دکمه</button>
                </div>
                <div>
                    <button class="btn btn--enterprise btn--small">دکمه</button>
                    <button class="btn btn--enterprise btn--medium">دکمه</button>
                    <button class="btn btn--enterprise btn--large">دکمه</button>
                    <button class="btn btn--enterprise btn--large loading">دکمه</button>
                    <button class="btn btn--enterprise btn--large" disabled>دکمه</button>
                </div>
                <div>
                    <button class="btn btn--outline-primary btn--small">دکمه</button>
                    <button class="btn btn--outline-primary btn--medium">دکمه</button>
                    <button class="btn btn--outline-primary btn--large">دکمه</button>
                    <button class="btn btn--outline-primary btn--large loading">دکمه</button>
                    <button class="btn btn--outline-primary btn--large" disabled>دکمه</button>
                </div>
                <div>
                    <button class="btn btn--outline-red btn--small">دکمه</button>
                    <button class="btn btn--outline-red btn--medium">دکمه</button>
                    <button class="btn btn--outline-red btn--large">دکمه</button>
                    <button class="btn btn--outline-red btn--large" disabled>دکمه</button>
                </div>
                <div>
                    <button class="btn btn--outline-gray btn--small">دکمه</button>
                    <button class="btn btn--outline-gray btn--medium">دکمه</button>
                    <button class="btn btn--outline-gray btn--large">دکمه</button>
                    <button class="btn btn--outline-gray btn--large" disabled>دکمه</button>
                </div>
                <div>
                    <div class="custom-switch custom-switch--small">
                        <input class="custom-switch-input" type="checkbox" id="custom-checkbox">
                        <label class="custom-switch-label" for="custom-checkbox">Switch small</label>
                    </div>
                    <div class="custom-switch custom-switch--small">
                        <input class="custom-switch-input" disabled type="checkbox" id="custom-checkbox-3">
                        <label class="custom-switch-label" for="custom-checkbox-3">Switch small disabled</label>
                    </div>
                    <div class="custom-switch custom-switch--small">
                        <input class="custom-switch-input" disabled checked type="checkbox" id="custom-checkbox-4">
                        <label class="custom-switch-label" for="custom-checkbox-4">Switch small disabled</label>
                    </div>
                </div>
                <div dir="rtl">
                    <div class="custom-switch custom-switch--small">
                        <input class="custom-switch-input" type="checkbox" id="custom-checkbox-7">
                        <label class="custom-switch-label" for="custom-checkbox-7">راست به چپ</label>
                    </div>
                    <div class="custom-switch custom-switch--small">
                        <input class="custom-switch-input" disabled type="checkbox" id="custom-checkbox-5">
                        <label class="custom-switch-label" for="custom-checkbox-5">راست به چپ</label>
                    </div>
                    <div class="custom-switch custom-switch--small">
                        <input class="custom-switch-input" disabled checked type="checkbox" id="custom-checkbox-6">
                        <label class="custom-switch-label" for="custom-checkbox-6">راست به چپ</label>
                    </div>
                </div>
                <div>
                    <div class="custom-switch custom-switch--large">
                        <input class="custom-switch-input" type="checkbox" id="custom-checkbox-1">
                        <label class="custom-switch-label" for="custom-checkbox-1">
                            <span class="active-label">فعال</span>
                            <span class="inactive-label">غیرفعال</span>
                        </label>
                    </div>
                </div>
                <div>
                    <div class="custom-radio">
                        <input class="custom-radio-input" type="radio" id="customRadio1" name="customRadio">
                        <label class="custom-radio-label" for="customRadio1">Toggle this custom radio</label>
                    </div>
                    <div class="custom-radio">
                        <input class="custom-radio-input" type="radio" id="customRadio2" name="customRadio">
                        <label class="custom-radio-label" for="customRadio2">Or toggle this other custom radio</label>
                    </div>
                </div>
                <div>
                    <div class="custom-checkbox">
                        <input class="custom-checkbox-input" type="checkbox" id="check1">
                        <label class="custom-checkbox-label" for="check1">Checkbox</label>
                    </div>
                    <div class="custom-checkbox">
                        <input class="custom-checkbox-input" type="checkbox" id="check2">
                        <label class="custom-checkbox-label" for="check2">Second Checkbox</label>
                    </div>
                </div>
                <div dir="rtl">
                    <div class="custom-checkbox">
                        <input class="custom-checkbox-input" type="checkbox" id="check4">
                        <label class="custom-checkbox-label" for="check4">راست به چپ</label>
                    </div>
                    <div class="custom-checkbox">
                        <input class="custom-checkbox-input" type="checkbox" id="check3">
                        <label class="custom-checkbox-label" for="check3">راست به چپ</label>
                    </div>
                </div>
                <div>
                    <div class="alert alert--danger">
                        It was not possible to get the domain expiration date.
                    </div>
                    <div class="alert alert--warning">
                        It was not possible to get the domain expiration date.
                    </div>
                    <div class="alert alert--success">
                        It was not possible to get the domain expiration date.
                    </div>
                </div>
                <div>
                    <span class="status-badge status-badge--danger">Faulty</span>
                    <span class="status-badge status-badge--warning">Healthy</span>
                    <span class="status-badge status-badge--success">Warning</span>
                </div>
                <div>
                    <div class="pagination">
                        <a href="" class="pagination-link prev"></a>
                        <a href="" class="pagination-link">1</a>
                        <a href="" class="pagination-link active">2</a>
                        <a href="" class="pagination-link">3</a>
                        <a href="" class="pagination-link">4</a>
                        <a href="" class="pagination-link">5</a>
                        <a href="" class="pagination-link next"></a>
                    </div>
                </div>
            </p>
        </div>
        <div class="arvan-wrapper-card">
            <div class="ar-auth">
                <h1 class="mb-24">پیکربندی شبکه توزیع محتوا</h1>
                <article class="ar-card p-24">
                    <h2 class="mb-8">کلید CDN API</h2>
                    <p class="font-14 font-weight-medium mb-8">
                        برای دریافت کلید دسترسی لازم است با مراجعه به بخش تنظیمات و افزودن ماشین جدید٬ کلید دسترسی جدیدی ایجاد کرده و آن را در بخش زیر وارد نمایید.
                    </p>
                    <a class="link-with-icon icon-end mb-16" href="#">ورود به پنل</a>
                    <p class="mb-8 color-gray-900 font-weight-medium">کلید دسترسی</p>
                    <div class="auth-field-group">
                        <input class="auth-input form-text-input dir-ltr" type="text" placeholder="API Key">
                        <button class="btn btn--primary btn--medium ms-16">ذخیره</button>
                    </div>
                </article>
            </div>
        </div>
        <div class="arvan-wrapper-card">
            <div class="ar-dashboard">
                <h1 class="mb-24">پیشخان</h1>
                <article class="ar-card action-card">
                    <div class="action-card__content">
                        <h2 class="action-card__title">تنظیمات بهینه برای وردپرس</h2>
                        <p class="action-card__desc">با کلیک بر روی دکمه‌ی مقابل به صورت خودکار تنظیمات بهینه متناسب با وردپرس برای شما عمال خواهد شد.</p>
                    </div>
                    <div class="action-card__action">
                        <button class="btn btn--primary btn--medium px-24">اعمال تنظیمات</button>
                    </div>
                </article>
                <article class="ar-card action-card">
                    <div class="action-card__content">
                        <h2 class="action-card__title">DDoS جلوگیری از حملات </h2>
                        <p class="action-card__desc">
                        تمامی ‌سرورهای آروان به‌شکل خودکار از حملات DDoS در لایه‌ی شبکه جلوگیری می‌کنند. این کار به‌کمک و ترکیب چند روش مختلف انجام می‌شود تا از ورود بسته‌های دست‌کاری شده و متعدد از یک منبع، جلوگیری کند.شما می توانید با فعال کردن این سرویس از حملات لایه ی بالا تر نیز جلوگیری کنید.
                        </p>
                        <p class="desc-with-dot">برای اعمال تنظیمات پیشرفته تر می توانید به پنل آروان مراجعه کنید.</p>
                    </div>
                    <div class="action-card__action">
                        <div class="custom-switch custom-switch--large mb-16">
                            <input class="custom-switch-input" checked type="checkbox" id="custom-checkbox-8">
                            <label class="custom-switch-label" for="custom-checkbox-8">فعال</label>
                        </div>
                        <a class="btn btn--outline-primary btn--medium" href="#">ورود به پنل</a>
                    </div>
                </article>
                <article class="ar-card action-card">
                    <div class="action-card__content">
                        <h2 class="action-card__title">تنظیمات کش</h2>
                        <p class="action-card__desc">
                        هنگام فعال شدن این امکان، می توانید تعیین کنید محتوای وبسایت شما در آروان کش شود.
                        </p>
                    </div>
                    <div class="action-card__action">
                        <div class="custom-switch custom-switch--large">
                            <input class="custom-switch-input" type="checkbox" id="custom-checkbox-9">
                            <label class="custom-switch-label" for="custom-checkbox-9">غیر فعال</label>
                        </div>
                    </div>
                </article>
                <article class="ar-card action-card">
                    <div class="action-card__content">
                        <h2 class="action-card__title">حذف اطلاعات کش‌شده</h2>
                        <p class="action-card__desc">
                            این قابلیت به شما این امکان را می دهد با پاکسازی اطلاعات کش‌شده از سرورهای آروان، نسخه جدید اطلاعات از روی وب سرور شما دریافت شود.
                        </p>
                        <p class="desc-with-dot">
                             پاک کردن همه چیز: <span class="font-weight-medium">هیچ گونه محتوایی سمت آروان کش نمی شود. درخواست ها مستقیم به سمت سرورهای اصلی ارسال می شود.</span>
                        </p>
                    </div>
                    <div class="action-card__action">
                        <button class="btn btn--outline-red btn--medium ar-modal-toggle" data-modal="modal-one">پاک کردن همه چیز</button>
                    </div>
                </article>
                <article class="ar-card action-card">
                    <div class="action-card__content">
                        <h2 class="action-card__title">وضعیت برنامه‌نویسی</h2>
                        <p class="action-card__desc">
                        به‌منظور سهولت کار برنامه‌نویسان برای دیدن لحظه‌ای تغییرات در موقعیت‌های ويژه، می‌توان از این گزینه استفاده کرد.با فعال شدن این گزینه، هیچ‌کدام از محتوای استاتیک و داینامیک کش نمی‌شوند و تنظیمات بخش «شتاب‌دهی وب» نیز غیرفعال می‌شود.
                        </p>
                    </div>
                    <div class="action-card__action">
                        <div class="custom-switch custom-switch--large">
                            <input class="custom-switch-input" type="checkbox" id="custom-checkbox-10">
                            <label class="custom-switch-label" for="custom-checkbox-10">غیر فعال</label>
                        </div>
                    </div>
                </article>
                <article class="ar-card action-card">
                    <div class="action-card__content">
                        <h2 class="action-card__title">دسترسی همیشگی</h2>
                        <p class="action-card__desc">
                            هنگام فعال شدن این امکان، با از دسترس خارج شدن وب‌سایت یا وب‌سرور شما، آخرین نسخه‌ی نگهداری شده در آروان به کاربران نشان داده خواهد شد.آروان تنها زمانی می‌تواند صفحه‌ی اصلی و صفحات پویا را نشان دهد که اجازه‌ی کش شدن آن، از قبل داده شده باشد.
                        </p>
                    </div>
                    <div class="action-card__action">
                        <div class="custom-switch custom-switch--large">
                            <input class="custom-switch-input" type="checkbox" id="custom-checkbox-11">
                            <label class="custom-switch-label" for="custom-checkbox-11">غیر فعال</label>
                        </div>
                    </div>
                </article>
                <div class="ar-modal" id="modal-one">
                    <header class="ar-modal__header">
                        <div class="ar-modal__title">پاک کردن همه چیز؟</div>
                        <button class="ar-modal__close" data-action="close">
                            <svg width="24" height="24" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg">
                                <path d="M16 8L8 16M16 16L8 8" stroke="#647E9A" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/>
                            </svg>
                        </button>
                    </header>
                    <div class="ar-modal__content">
                        <div class="ar-mddal__icon">
                            <svg width="32" height="28" viewBox="0 0 32 28" fill="none" xmlns="http://www.w3.org/2000/svg">
                                <path d="M13.7195 3.14718L2.42621 22.0005C2.19336 22.4037 2.07016 22.8609 2.06886 23.3265C2.06755 23.7922 2.18819 24.25 2.41877 24.6546C2.64936 25.0591 2.98184 25.3962 3.38315 25.6323C3.78446 25.8685 4.24061 25.9954 4.70621 26.0005H27.2929C27.7585 25.9954 28.2146 25.8685 28.6159 25.6323C29.0172 25.3962 29.3497 25.0591 29.5803 24.6546C29.8109 24.25 29.9315 23.7922 29.9302 23.3265C29.9289 22.8609 29.8057 22.4037 29.5729 22.0005L18.2795 3.14718C18.0418 2.75533 17.7072 2.43134 17.3078 2.2065C16.9084 1.98165 16.4579 1.86353 15.9995 1.86353C15.5412 1.86353 15.0906 1.98165 14.6913 2.2065C14.2919 2.43134 13.9572 2.75533 13.7195 3.14718V3.14718Z" stroke="#EE5353" stroke-width="3" stroke-linecap="round" stroke-linejoin="round"/>
                                <path d="M16 10V15.3333" stroke="#EE5353" stroke-width="3" stroke-linecap="round" stroke-linejoin="round"/>
                                <path d="M16 20.6667H16.0133" stroke="#EE5353" stroke-width="3" stroke-linecap="round" stroke-linejoin="round"/>
                            </svg> 
                        </div>
                        <h2 class="mb-8">آیا نسبت به حذف تمامی فایل‌ها اطمینان دارید؟</h2>
                        <p class="font-12 font-weight-medium m-0 text-align-center">
                            پاکسازی فایل‌های کش شده می تواند به طور موقت سرعت وب سایت شما
                            را کاهش دهد.
                        </p>
                    </div>
                    <footer class="ar-modal__footer">
                        <button class="btn btn--outline-gray btn--medium me-16" data-action="close">انصراف</button>
                        <button class="btn btn--red btn--medium">حذف</button>
                    </footer>
                </div>
            </div>
        </div>
        <div class="arvan-wrapper-card">
            <div class="ar-troubleshoot">
                <header class="troubleshoot-header">
                    <div class="me-16">
                        <h1 class="troubleshoot-title mb-8">عیب یابی</h1>
                        <p class="font-14 font-weight-medium m-0">
                            با استفاده از سرویس عیب یابی می‌توانید پارامترهای مختلف، مرتبط با سرویس و ترافیک خود را چک کنید و در صورت وجود مشکل به شما اطلاع داده خواهد شد. این سرویس چندین بخش از ارتباط وب سایت را چک می‌کند و باعث ایجاد ارتباطی بهینه و امن می‌شود.
                        </p>
                    </div>
                    <button class="troubleshoot-reload btn btn--primary btn--medium">عیب یابی مجدد</button>
                </header>
                <div class="troubleshoot-content">
                    <h2>گزارش آخرین عیب یابی (۱۷ آبان ۱۴۰۱ - ۱۶:۰۲)</h2>
                    <div class="ar-card ar-accordion troubleshoot-accordion">
                        <div class="ar-accordion__toggle troubleshoot-accorion__toggle">
                            <div class="ar-accordion__title">انقضای دامنه</div>
                            <span class="status-badge status-badge--danger">دارای مشکل</span>
                        </div>
                        <div class="ar-accordion__content troubleshoot-accorion__content">
                            <p class="font-14 font-weight-medium mb-8">برای جلوگیری از قطع سرویس‌ها، دامنه خود را به موقع تمدید کنید.</p>
                            <div class="alert alert--danger">
                                امکان دریافت تاریخ انقضای دامنه وجود نداشت.
                            </div>
                        </div>
                    </div>
                    <div class="ar-card ar-accordion troubleshoot-accordion">
                        <div class="ar-accordion__toggle troubleshoot-accorion__toggle">
                            <div class="ar-accordion__title">WHOIS بررسی اطلاعات</div>
                            <span class="status-badge status-badge--success">سالم</span>
                        </div>
                        <div class="ar-accordion__content troubleshoot-accorion__content">
                            <p class="font-14 font-weight-medium mb-8">برای جلوگیری از قطع سرویس‌ها، دامنه خود را به موقع تمدید کنید.</p>
                            <div class="alert alert--danger">
                                امکان دریافت تاریخ انقضای دامنه وجود نداشت.
                            </div>
                        </div>
                    </div>
                    <div class="ar-card ar-accordion troubleshoot-accordion">
                        <div class="ar-accordion__toggle troubleshoot-accorion__toggle">
                            <div class="ar-accordion__title">WHOIS بررسی اطلاعات</div>
                            <span class="status-badge status-badge--warning">هشدار</span>
                        </div>
                        <div class="ar-accordion__content troubleshoot-accorion__content">
                            <p class="font-14 font-weight-medium mb-8">برای جلوگیری از قطع سرویس‌ها، دامنه خود را به موقع تمدید کنید.</p>
                            <div class="alert alert--warning">
                                امکان دریافت تاریخ انقضای دامنه وجود نداشت.
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
        <div class="arvan-wrapper-card">
            <div class="ar-acceleration">
                <h1 class="mb-8 acceleration-title">شتاب دهی وب</h1>
                <p class="font-14 font-weight-medium">
                    با استفاده از امکانات مختلف بخش شتاب‌دهی وب،‌ می‌توانید سرعت بارگذاری وب‌سایت خود را بهبود دهید. به این ترتیب، علاوه بر تجربه‌ی کاربری بهتر، امکان بهبود سئو وب‌سایت خود را نیز خواهید داشت.
                </p>
                <article class="ar-card p-24 mb-24">
                    <h2 class="mb-8">بهینه‌سازی فایل‌های CSS و JavaScript</h2>
                    <p class="font-14 font-weight-medium mb-16">
                        حجم فایل‌ها را از طریق فشرده‌سازی، حذف فضای خالی و پاک‌سازی کامنت‌ها، کاهش می‌دهد.
                    </p>
                    <div>
                        <div class="custom-switch custom-switch--large me-24">
                            <input class="custom-switch-input" checked type="checkbox" id="custom-checkbox-12">
                            <label class="custom-switch-label" for="custom-checkbox-12">CSS</label>
                        </div>
                        <div class="custom-switch custom-switch--large">
                            <input class="custom-switch-input" checked type="checkbox" id="custom-checkbox-13">
                            <label class="custom-switch-label" for="custom-checkbox-13">JavaScript</label>
                        </div>
                    </div>
                </article>
                <article class="ar-card p-24 mb-24">
                    <h2 class="mb-8">فشرده‌سازی تصاویر</h2>
                    <p class="font-14 font-weight-medium mb-16">
                        ﻓﺮﻣﺖ ﺗﺼﺎوﯾﺮ را ﺑﻪ Webp ﺗﺒﺪﯾﻞ و ﺳﺮﻋﺖ ﺑﺎرﮔﺬاری را اﻓﺰاﯾﺶ ﻣﯽ‌دﻫﺪ.
                    </p>
                    <div>
                        <div class="custom-switch custom-switch--large me-24">
                            <input class="custom-switch-input" checked type="checkbox" id="custom-checkbox-14">
                            <label class="custom-switch-label" for="custom-checkbox-14">JPG</label>
                        </div>
                        <div class="custom-switch custom-switch--large me-24">
                            <input class="custom-switch-input" checked type="checkbox" id="custom-checkbox-15">
                            <label class="custom-switch-label" for="custom-checkbox-15">PNG</label>
                        </div>
                        <div class="custom-switch custom-switch--large">
                            <input class="custom-switch-input" checked type="checkbox" id="custom-checkbox-16">
                            <label class="custom-switch-label" for="custom-checkbox-16">GIF</label>
                        </div>
                    </div>
                </article>
                <article class="ar-card p-24 mb-24">
                    <div class="display-flex align-items-start">
                        <div class="flex-grow-1 me-16 mb-16">
                            <div class="custom-switch custom-switch--large mb-8">
                                <input class="custom-switch-input" checked type="checkbox" id="custom-checkbox-17">
                                <label class="custom-switch-label" for="custom-checkbox-17"><h2 class="m-0">تغییر اندازه‌ی تصاویر</h2></label>
                            </div>
                            <p class="font-14 font-weight-medium m-0">
                                ﺳﺮوﯾﺲ CDN ﺗﺼﺎوﯾﺮ را ﻣﺘﻨﺎﺳﺐ ﺑﺎ اﺑﻌﺎد درﺧﻮاستی کارﺑﺮ ﻧﻤﺎﯾﺶ ﻣﯽ‌دﻫﺪ و ﺑﺎر اﺿﺎﻓﻪ را از روی ﺳﺮور اﺻﻠﯽ ﺷﻤﺎ ﺑﺮﻣﯽ‌دارد. <br/>
                                ﭘﺲ از ﻓﻌﺎل‌ﺳﺎزی، اﺑﻌﺎد دﻟﺨﻮاه را در اداﻣﻪ‌ی ﻧﺸﺎﻧﯽ ﻓﺎﯾﻞ اﺿﺎﻓﻪ ﮐﻨﯿﺪ. ﻣﺜﺎل:
                            </p>
                        </div>
                        <button class="btn btn--enterprise btn--medium">ارتقا به حرفه ای</button>
                    </div>
                    <p class="m-0 dir-ltr ar-example-msg">Arvancloud.ir/imagename.jpg?width=100&height=50</p>
                </article>
            </div>
        </div>
        <div class="arvan-wrapper-card">
            <div class="ar-https-visual">
                <div>
                    <img class="mb-8" src="<?php echo ACCDN_PLUGIN_ROOT_URL . 'assets/images/browser.png'; ?>" alt="browser">
                    <div class="https-visual__text">Browser</div>
                </div>
                <div class="display-flex">
                    <span>
                        <img src="<?php echo ACCDN_PLUGIN_ROOT_URL . 'assets/images/direction-red.svg'; ?>" alt="">
                    </span>
                    <span class="https-visual__text mx-40 color-red-500 font-14">HTTP</span>
                    <span>
                        <img src="<?php echo ACCDN_PLUGIN_ROOT_URL . 'assets/images/direction-red.svg'; ?>" alt="">
                    </span>
                </div>
                <div>
                    <img class="mb-8" src="<?php echo ACCDN_PLUGIN_ROOT_URL . 'assets/images/arvan-logo.svg'; ?>" alt="arvan logo">
                    <div class="https-visual__text font-weight-bold color-green-500">ArvanCloud</div>
                </div>
                <div class="display-flex">
                    <span>
                        <img src="<?php echo ACCDN_PLUGIN_ROOT_URL . 'assets/images/direction-green.svg'; ?>" alt="">
                    </span>
                    <span class="https-visual__text mx-40 color-green-500 font-14">Automatic</span>
                    <span>
                        <img src="<?php echo ACCDN_PLUGIN_ROOT_URL . 'assets/images/direction-green.svg'; ?>" alt="">
                    </span>
                </div>
                <div>
                    <img class="mb-8" src="<?php echo ACCDN_PLUGIN_ROOT_URL . 'assets/images/server.png'; ?>" alt="">
                    <div class="https-visual__text">Servers</div>
                </div>
            </div>
        </div>
        <div class="arvan-wrapper-card">
            <div class="ar-https">
                <div class="custom-switch custom-switch--large mb-8">
                    <input class="custom-switch-input" checked type="checkbox" id="custom-checkbox-17">
                    <label class="custom-switch-label" for="custom-checkbox-17">
                        <h1 class="m-0">HTTPS ﻓﻌﺎل‌ﺳﺎزی</h1>
                    </label>
                </div>
                <p class="mb-24 font-14 font-weight-medium">
                    پروتکل امن SSL/TLS روی دامنه‌ی شما فعال می‌شود. برای فعال شدن HTTPS  برروی دامنه، لازم است، Name Server های دامنه را با رکوردهای آروان جایگزین کرده باشید و نماد ابر را روی رکورد های دامنه، روشن باشد.
                </p>
                <article class="ar-card p-24">
                    <header class="display-flex align-items-start mb-24">
                        <div class="me-16 flex-grow-1">
                            <h2 class="mb-8">گواهینامه‌ها</h2>
                            <p class="font-14 font-weight-medium m-0">برای فعالسازی https لازم است یک گواهینامه فعال داشته باشید. </p>
                        </div>
                        <a class="btn btn--outline-primary btn--medium certificate-button" href="">گواهینامه شخصی</a>
                    </header>
                    <div class="certificate-table">
                        <div class="certificate-table__row header-row">
                            <div class="certificate-table__col type-col">نوع</div>
                            <div class="certificate-table__col domain-col">زیردامنه ها</div>
                            <div class="certificate-table__col status-col">وضعیت</span></div>
                            <div class="certificate-table__col duration-col">ﻣﺪت زﻣﺎن اﻋﺘﺒﺎر </div>
                        </div>
                        <div class="ar-card ar-accordion certificate-accordion">
                            <div class="certificate-table__row certificate-row">
                                    <div class="certificate-table__col type-col">
                                        <div class="custom-checkbox">
                                        <input class="custom-checkbox-input" checked type="checkbox" id="custom-checkbox-18">
                                        <label class="custom-checkbox-label" for="custom-checkbox-18">گواهینامه‌ی آروان</label>
                                    </div>
                                </div>
                                <div class="certificate-table__col domain-col">sportbama.ir ,  sport.ir/blog</div>
                                <div class="certificate-table__col status-col"><span class="ar-status ar-status--success">معتبر</span></div>
                                <div class="certificate-table__col duration-col">۴۳ روز</div>
                                <div class="certificate-table__arrow ar-accordion__toggle"></div>
                            </div>
                            <div class="ar-accordion__content certificate-accordion__content">
                                <div class="certificate-accordion__content-box">
                                    <p class="mb-8 font-14 color-gray-900">
                                        <span class="font-weight-bold me-4">صادر شده توسط: </span>
                                        <span>Lets Encrypt</span>
                                    </p>
                                    <p class="m-0 font-14 color-gray-900">
                                        <span class="font-weight-bold me-4">اعتبار تا تاریخ: </span>
                                        <span>۱۴۰۲/۰۶/۱۴</span>
                                    </p>
                                </div>
                            </div>
                        </div>
                    </div>
                </article>
            </div>
        </div>
        <div class="arvan-wrapper-card">
            <div class="ar-plans">
                <h1 class="mb-8 plans-title">انتخاب بسته</h1>
                <p class="font-14 font-weight-medium mb-24">
                    بازگشت به بسته‌ی پایین‌تر, یک بار در روز، ۲ بار در هفته و ۳ بار در ماه امکان‌پذیر است. اما در نظر داشته باشید که قبل از انجام این‌کار باید قابلیت‌های موجود در بسته‌های بالاتر را خاموش یا غیرفعال کنید.
                </p>
                <div class="ar-plans-row">
                    <div class="ar-plans-col">
                        <article class="ar-plan active">
                            <h2 class="ar-plan__title">
                                <img class="me-8" src="<?php echo ACCDN_PLUGIN_ROOT_URL . 'assets/images/cloud-one.svg'; ?>" alt="cloud icon">
                                پایه
                            </h2>
                            <div class="ar-plan__price">
                                <span class="price-number">۰</span>
                                <span class="price-label">تومان</span>
                            </div>
                            <p class="font-14 font-weight-medium color-gray-700 mb-8">+ به ازای مصرف ماهانه</p>
                            <button class="btn btn--primary btn--medium mb-24 w-full">فعال</button>
                            <p class="ar-plan__desc">
                                برای پروژه های شخصی و سبک که امکانات پایه را استفاده می‌کنند و به دنبال بهبود امنیت و سرعت هستند. 
                            </p>
                            <ul class="ar-plan__list">
                                <li class="ar-plan__list-item item-icon-check">مدیریت DNS و فعال سازی CDN</li>
                                <li class="ar-plan__list-item item-icon-check">گواهی نامه SSL رایگان</li>
                                <li class="ar-plan__list-item item-icon-check">مدیریت Cache ترافیک</li>
                                <li class="ar-plan__list-item item-icon-check">شتابدهی صفحات وب</li>
                            </ul>
                        </article>
                    </div>
                    <div class="ar-plans-col">
                        <article class="ar-plan">
                            <h2 class="ar-plan__title">
                                <img class="me-8" src="<?php echo ACCDN_PLUGIN_ROOT_URL . 'assets/images/cloud-two.svg'; ?>" alt="cloud icon">
                                رشد
                            </h2>
                            <div class="ar-plan__price">
                                <span class="price-number">۷۹۰٬۰۰۰</span>
                                <span class="price-label">تومان</span>
                            </div>
                            <p class="font-14 font-weight-medium color-gray-700 mb-8">+ به ازای مصرف ماهانه</p>
                            <button class="btn btn--primary btn--medium mb-24 w-full">فعالسازی</button>
                            <p class="ar-plan__desc">
                                برای استارت آپ ها و محصول های سایز کوچک که در حال رشد و توسعه هستند و نیاز به امنیت مناسب و افزایش سرعت دارند
                            </p>
                            <ul class="ar-plan__list">
                                <li class="ar-plan__list-item item-icon-plus">امکانات سرویس  پایه</li>
                                <li class="ar-plan__list-item item-icon-check">امکانات پایه دیواره آتش</li>
                                <li class="ar-plan__list-item item-icon-check">صفحات خطای اختصاصی</li>
                                <li class="ar-plan__list-item item-icon-check">گواهی SSL شخصی</li>
                            </ul>
                        </article>
                    </div>
                    <div class="ar-plans-col">
                        <article class="ar-plan">
                            <h2 class="ar-plan__title">
                                <img class="me-8" src="<?php echo ACCDN_PLUGIN_ROOT_URL . 'assets/images/cloud-three.svg'; ?>" alt="cloud icon">
                                حرفه‌ای
                            </h2>
                            <div class="ar-plan__price">
                                <span class="price-number">۷٬۹۰۰٬۰۰۰</span>
                                <span class="price-label">تومان</span>
                            </div>
                            <p class="font-14 font-weight-medium color-gray-700 mb-8">+ به ازای مصرف ماهانه</p>
                            <button class="btn btn--primary btn--medium mb-24 w-full">فعالسازی</button>
                            <p class="ar-plan__desc">
                                برای شرکت ها و محصول های حرفه ای که به یک بلوغ توسعه رسیده اند و نیاز به مدیریت بهتر، امنیت بالاتر و پایداری بالا دارند.
                            </p>
                            <ul class="ar-plan__list">
                                <li class="ar-plan__list-item item-icon-plus">امکانات سرویس رشد</li>
                                <li class="ar-plan__list-item item-icon-check">امکانات پیشرفته دیواره آتش  و WAF</li>
                                <li class="ar-plan__list-item item-icon-check">محدودیت نرخ درخواست</li>
                                <li class="ar-plan__list-item item-icon-check">تغییر اندازه تصاویر</li>
                            </ul>
                        </article>
                    </div>
                    <div class="ar-plans-col">
                        <article class="ar-plan">
                            <h2 class="ar-plan__title">
                                <img class="me-8" src="<?php echo ACCDN_PLUGIN_ROOT_URL . 'assets/images/cloud-four.svg'; ?>" alt="cloud icon">
                                سازمانی
                            </h2>
                            <div class="mb-8">
                                <span class="font-16 font-weight-bold color-green-500">اختصاصی</span>
                            </div>
                            <p class="font-16 font-weight-bold color-gray-700 mb-8">بسته قراردادی</p>
                            <button class="btn btn--primary btn--medium mb-24 w-full">فعالسازی</button>
                            <p class="ar-plan__desc">
                                برای شرکت ها و سازمان های بزرگ که ترافیک بالایی دارند، امکانات سفارشی نیاز دارند و محصول نرم افزاری بخش مهمی از کسب و کار آنهاست 
                            </p>
                            <ul class="ar-plan__list">
                                <li class="ar-plan__list-item item-icon-plus">امکانات سرویس حرفه ای</li>
                                <li class="ar-plan__list-item item-icon-check">ارسال و مدیریت  لاگ نامحدود</li>
                                <li class="ar-plan__list-item item-icon-check">مسیر یابی هوشمند</li>
                                <li class="ar-plan__list-item item-icon-check">قابلیت توزیع پذیری و  سفارشی سازی ترافیک</li>
                            </ul>
                        </article>
                    </div>
                </div>
                <div class="text-align-center">
                    <a class="link-with-icon icon-position-start link-icon-external" href="#">مشاهده جزئیات همه‌ی پلن‌ها</a>
                </div>
            </div>
        </div>
        <div class="arvan-wrapper-card">
            <div class="ar-reports">
                <header class="reports-header mb-24">
                    <h1 class="reports-title">گزارش‌ها</h1>
                    <div class="reports-filter">
                        <span class="reports-filter__item">۳ ساعت</span>
                        <span class="reports-filter__item">۶ ساعت</span>
                        <span class="reports-filter__item">۱۲ ساعت</span>
                        <span class="reports-filter__item active">۲۴ ساعت</span>
                        <span class="reports-filter__item">۱ هفته</span>
                        <span class="reports-filter__item">۱ ماه</span>
                    </div>
                </header>
                <div class="reports-row">
                    <div class="reports-col reports-col-6 mb-16">
                        <div class="ar-card p-24 traffic-saved">
                            <h2>ترافیک صرفه جویی شده</h2>
                            <div class="report-chart-wrap">
                                <canvas id="traffic-saved"></canvas>
                            </div>
                            <footer>
                                <div class="report-info">
                                    <span class="report-info__label">ترافیک صرفه‌جویی شده به کمک آروان:</span>
                                    <span class="report-info__badge report-info__badge--green">۱۸۳.۹۳۷ GB</span>
                                </div>
                                <div class="report-info">
                                    <span class="report-info__label">حجم کل ترافیک:</span>
                                    <span class="report-info__badge report-info__badge--gray">۸۵۳.۹۸۷ GB</span>
                                </div>
                            </footer>
                        </div>
                    </div>
                    <div class="reports-col reports-col-6 mb-16">
                        <div class="ar-card p-24 request-saved">
                            <h2>درخواست صرفه جویی شده</h2>
                            <div class="report-chart-wrap">
                                <canvas id="request-saved"></canvas>
                            </div>
                            <footer>
                                <div class="report-info">
                                    <span class="report-info__label">درخواست‌های صرفه‌جویی شده به کمک آروان:</span>
                                    <span class="report-info__badge report-info__badge--green">۱۸۵,۰۰۹</span>
                                </div>
                                <div class="report-info">
                                    <span class="report-info__label">حجم کل درخواست‌ها:</span>
                                    <span class="report-info__badge report-info__badge--gray">۸۵,۰۰۹</span>
                                </div>
                            </footer>
                        </div>
                    </div>
                    <div class="reports-col reports-col-12 mb-16">
                        <div class="ar-card p-24">
                            <h2>تحلیل ترافیک</h2>
                            <canvas id="traffic-analysis"></canvas>
                        </div>
                    </div>
                    <div class="reports-col reports-col-12 mb-48">
                        <div class="ar-card p-24">
                            <h2>تحلیل کاربران</h2>
                            <canvas id="users-analysis"></canvas>
                        </div>
                    </div>
                </div>
            </div>
            <div class="ar-reports">
                <header class="reports-header mb-24">
                    <h1 class="reports-title">موقعیت جغرافیایی</h1>
                    <div class="reports-filter">
                        <span class="reports-filter__item">۳ ساعت</span>
                        <span class="reports-filter__item">۶ ساعت</span>
                        <span class="reports-filter__item">۱۲ ساعت</span>
                        <span class="reports-filter__item active">۲۴ ساعت</span>
                        <span class="reports-filter__item">۱ هفته</span>
                        <span class="reports-filter__item">۱ ماه</span>
                    </div>
                </header>
                <div class="reports-row">
                    <div class="reports-col reports-col-12 mb-24">
                        <div class="ar-card p-24">
                            <h2>ترافیک کاربران</h2>
                            <canvas id="geo"></canvas>
                        </div>
                    </div>
                    <div class="reports-col reports-col-12">
                        <div>
                            <h2 class="mb-24">فهرست کشورها</h2>
                            <div class="report-table mb-8">
                                <div class="report-table__row header-row">
                                    <div class="report-table__col number-col">شماره</div>
                                    <div class="report-table__col country-col">نام کشور</div>
                                    <div class="report-table__col traffic-col">ترافیک</div>
                                    <div class="report-table__col request-col">درخواست ها</div>
                                </div>
                                <div class="report-table__row">
                                    <div class="report-table__col number-col">
                                        <span class="report-table__number">۱</span>
                                    </div>
                                    <div class="report-table__col country-col">
                                        United Kingdom of Great Britain and Northern Ireland
                                    </div>
                                    <div class="report-table__col traffic-col">
                                        ۲۳۰٫۲۴ کیلوبایت
                                    </div>
                                    <div class="report-table__col request-col">
                                        ۲۱
                                    </div>
                                </div>
                                <div class="report-table__row">
                                    <div class="report-table__col number-col">
                                        <span class="report-table__number">۲</span>
                                    </div>
                                    <div class="report-table__col country-col">
                                        United Kingdom of Great Britain and Northern Ireland
                                    </div>
                                    <div class="report-table__col traffic-col">
                                        ۲۳۰٫۲۴ کیلوبایت
                                    </div>
                                    <div class="report-table__col request-col">
                                        ۲۱
                                    </div>
                                </div>
                            </div>
                            <div class="report-pagination-wrap">
                                <div class="pagination">
                                    <a href="" class="pagination-link prev"></a>
                                    <a href="" class="pagination-link">1</a>
                                    <a href="" class="pagination-link active">2</a>
                                    <a href="" class="pagination-link">3</a>
                                    <a href="" class="pagination-link">4</a>
                                    <a href="" class="pagination-link">5</a>
                                    <a href="" class="pagination-link next"></a>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
        <div class="arvan-footer arvan-wrapper-card">
            <div class="ar-footer-row">
                <div class="ar-footer-col">
                    <a class="ar-footer-link me-24" href="#">
                        <svg class="me-8" width="16" height="16" viewBox="0 0 16 16" fill="none" xmlns="http://www.w3.org/2000/svg">
                            <path d="M2.66668 2.66669H13.3333C14.0667 2.66669 14.6667 3.26669 14.6667 4.00002V12C14.6667 12.7334 14.0667 13.3334 13.3333 13.3334H2.66668C1.93334 13.3334 1.33334 12.7334 1.33334 12V4.00002C1.33334 3.26669 1.93334 2.66669 2.66668 2.66669Z" stroke="currentColor" stroke-linecap="round" stroke-linejoin="round"/>
                            <path d="M14.6667 4L8.00001 8.66667L1.33334 4" stroke="currentColor" stroke-linecap="round" stroke-linejoin="round"/>
                        </svg>
                        ارسال ایمیل
                    </a>
                    <a class="ar-footer-link me-24" href="#">
                        <svg class="me-8" width="16" height="16" viewBox="0 0 16 16" fill="none" xmlns="http://www.w3.org/2000/svg">
                            <path d="M10.0333 3.33335C10.6845 3.4604 11.2829 3.77886 11.752 4.24798C12.2211 4.7171 12.5396 5.31553 12.6666 5.96669M10.0333 0.666687C11.3862 0.816978 12.6477 1.4228 13.6108 2.38469C14.5739 3.34658 15.1813 4.60736 15.3333 5.96002M14.6666 11.28V13.28C14.6674 13.4657 14.6294 13.6495 14.555 13.8196C14.4806 13.9897 14.3715 14.1424 14.2347 14.2679C14.0979 14.3934 13.9364 14.489 13.7605 14.5485C13.5846 14.608 13.3982 14.6301 13.2133 14.6134C11.1619 14.3904 9.19131 13.6895 7.45998 12.5667C5.84919 11.5431 4.48353 10.1775 3.45998 8.56669C2.33329 6.82749 1.63214 4.84735 1.41331 2.78669C1.39665 2.60233 1.41856 2.41653 1.47764 2.2411C1.53673 2.06568 1.63169 1.90448 1.75649 1.76777C1.88128 1.63106 2.03318 1.52183 2.2025 1.44704C2.37183 1.37224 2.55487 1.33353 2.73998 1.33335H4.73998C5.06351 1.33017 5.37717 1.44474 5.62248 1.65571C5.8678 1.86668 6.02803 2.15965 6.07331 2.48002C6.15772 3.12006 6.31428 3.74851 6.53998 4.35335C6.62967 4.59197 6.64908 4.8513 6.59591 5.10061C6.54274 5.34992 6.41922 5.57876 6.23998 5.76002L5.39331 6.60669C6.34235 8.27572 7.72428 9.65765 9.39331 10.6067L10.24 9.76002C10.4212 9.58078 10.6501 9.45725 10.8994 9.40408C11.1487 9.35091 11.408 9.37032 11.6466 9.46002C12.2515 9.68572 12.8799 9.84227 13.52 9.92669C13.8438 9.97237 14.1396 10.1355 14.351 10.385C14.5624 10.6345 14.6748 10.9531 14.6666 11.28Z" stroke="currentColor" stroke-linecap="round" stroke-linejoin="round"/>
                        </svg> 
                        پشتیبانی
                    </a>
                    <a class="ar-footer-link me-24" href="#">
                        <svg class="me-8" width="16" height="16" viewBox="0 0 16 16" fill="none" xmlns="http://www.w3.org/2000/svg">
                            <path d="M12 8.66667V12.6667C12 13.0203 11.8595 13.3594 11.6095 13.6095C11.3594 13.8595 11.0203 14 10.6667 14H3.33333C2.97971 14 2.64057 13.8595 2.39052 13.6095C2.14048 13.3594 2 13.0203 2 12.6667V5.33333C2 4.97971 2.14048 4.64057 2.39052 4.39052C2.64057 4.14048 2.97971 4 3.33333 4H7.33333" stroke="currentColor" stroke-linecap="round" stroke-linejoin="round"/>
                            <path d="M10 2H14V6" stroke="currentColor" stroke-linecap="round" stroke-linejoin="round"/>
                            <path d="M6.66669 9.33333L14 2" stroke="currentColor" stroke-linecap="round" stroke-linejoin="round"/>
                        </svg>
                        پلن های شبکه توزیع محتوا
                    </a>
                </div>
                <div class="ar-footer-col">
                    <a class="ar-footer-social me-8" href="#">
                        <svg width="16" height="16" viewBox="0 0 16 16" fill="none" xmlns="http://www.w3.org/2000/svg">
                            <path d="M15.3333 1.99999C14.6949 2.45031 13.988 2.79473 13.24 3.01999C12.8385 2.55833 12.3048 2.23112 11.7113 2.08261C11.1178 1.9341 10.493 1.97145 9.92135 2.18963C9.34974 2.4078 8.85892 2.79626 8.51528 3.30247C8.17164 3.80868 7.99176 4.40821 7.99996 5.01999V5.68666C6.82838 5.71704 5.66748 5.4572 4.62063 4.93029C3.57379 4.40338 2.6735 3.62575 1.99996 2.66666C1.99996 2.66666 -0.666707 8.66666 5.33329 11.3333C3.96031 12.2653 2.32473 12.7326 0.666626 12.6667C6.66663 16 14 12.6667 14 4.99999C13.9993 4.81429 13.9815 4.62905 13.9466 4.44666C14.627 3.77565 15.1072 2.92847 15.3333 1.99999V1.99999Z" stroke="currentColor" stroke-linecap="round" stroke-linejoin="round"/>
                        </svg> 
                    </a>
                    <a class="ar-footer-social me-8" href="#">
                        <svg width="16" height="16" viewBox="0 0 16 16" fill="none" xmlns="http://www.w3.org/2000/svg">
                            <path d="M6.00004 12.6667C2.66671 13.6667 2.66671 11 1.33337 10.6667M10.6667 14.6667V12.0867C10.6917 11.7688 10.6488 11.4492 10.5407 11.1492C10.4327 10.8492 10.262 10.5756 10.04 10.3467C12.1334 10.1133 14.3334 9.32 14.3334 5.68C14.3332 4.74922 13.9752 3.85413 13.3334 3.18C13.6373 2.36567 13.6158 1.46557 13.2734 0.666666C13.2734 0.666666 12.4867 0.433332 10.6667 1.65333C9.13871 1.23921 7.52804 1.23921 6.00004 1.65333C4.18004 0.433332 3.39337 0.666666 3.39337 0.666666C3.05096 1.46557 3.02947 2.36567 3.33337 3.18C2.68679 3.85913 2.32839 4.76231 2.33337 5.7C2.33337 9.31333 4.53337 10.1067 6.62671 10.3667C6.40737 10.5933 6.23822 10.8636 6.13025 11.1599C6.02228 11.4563 5.97791 11.772 6.00004 12.0867V14.6667" stroke="currentColor" stroke-linecap="round" stroke-linejoin="round"/>
                        </svg> 
                    </a>
                    <a class="ar-footer-social me-8" href="#">
                        <svg width="16" height="16" viewBox="0 0 16 16" fill="none" xmlns="http://www.w3.org/2000/svg">
                            <path d="M11.3334 1.33331H4.66671C2.82576 1.33331 1.33337 2.8257 1.33337 4.66665V11.3333C1.33337 13.1743 2.82576 14.6666 4.66671 14.6666H11.3334C13.1743 14.6666 14.6667 13.1743 14.6667 11.3333V4.66665C14.6667 2.8257 13.1743 1.33331 11.3334 1.33331Z" stroke="currentColor" stroke-linecap="round" stroke-linejoin="round"/>
                            <path d="M10.6667 7.58002C10.7489 8.13485 10.6542 8.7015 10.3958 9.19936C10.1375 9.69723 9.72877 10.101 9.22776 10.3531C8.72675 10.6053 8.15897 10.6931 7.6052 10.604C7.05143 10.5149 6.53985 10.2534 6.14323 9.85679C5.74662 9.46018 5.48516 8.9486 5.39605 8.39483C5.30694 7.84105 5.39472 7.27328 5.64689 6.77227C5.89907 6.27125 6.3028 5.86251 6.80066 5.60418C7.29853 5.34585 7.86518 5.25108 8.42001 5.33335C8.98596 5.41727 9.50991 5.68099 9.91447 6.08556C10.319 6.49012 10.5828 7.01407 10.6667 7.58002Z" stroke="currentColor" stroke-linecap="round" stroke-linejoin="round"/>
                            <path d="M11.6666 4.33331H11.6733" stroke="currentColor" stroke-linecap="round" stroke-linejoin="round"/>
                        </svg>
                    </a>
                    <a class="ar-footer-social me-8" href="#">
                        <svg width="16" height="16" viewBox="0 0 16 16" fill="none" xmlns="http://www.w3.org/2000/svg">
                            <path d="M10.6666 5.33331C11.7275 5.33331 12.7449 5.75474 13.4951 6.50489C14.2452 7.25503 14.6666 8.27245 14.6666 9.33331V14H12V9.33331C12 8.97969 11.8595 8.64055 11.6094 8.3905C11.3594 8.14046 11.0202 7.99998 10.6666 7.99998C10.313 7.99998 9.97387 8.14046 9.72382 8.3905C9.47377 8.64055 9.33329 8.97969 9.33329 9.33331V14H6.66663V9.33331C6.66663 8.27245 7.08805 7.25503 7.8382 6.50489C8.58834 5.75474 9.60576 5.33331 10.6666 5.33331V5.33331Z" stroke="currentColor" stroke-linecap="round" stroke-linejoin="round"/>
                            <path d="M4.00004 6H1.33337V14H4.00004V6Z" stroke="currentColor" stroke-linecap="round" stroke-linejoin="round"/>
                            <path d="M2.66671 3.99998C3.40309 3.99998 4.00004 3.40303 4.00004 2.66665C4.00004 1.93027 3.40309 1.33331 2.66671 1.33331C1.93033 1.33331 1.33337 1.93027 1.33337 2.66665C1.33337 3.40303 1.93033 3.99998 2.66671 3.99998Z" stroke="currentColor" stroke-linecap="round" stroke-linejoin="round"/>
                        </svg>
                    </a>
                    <a class="ar-footer-social me-8" href="#">
                        <svg width="16" height="16" viewBox="0 0 16 16" fill="none" xmlns="http://www.w3.org/2000/svg">
                            <path d="M14.6667 1.33331L7.33337 8.66665" stroke="currentColor" stroke-linecap="round" stroke-linejoin="round"/>
                            <path d="M14.6667 1.33331L10 14.6666L7.33337 8.66665L1.33337 5.99998L14.6667 1.33331Z" stroke="currentColor" stroke-linecap="round" stroke-linejoin="round"/>
                        </svg> 
                    </a>
                </div>
            </div>
        </div>
    </div>

    <?php require_once( ACCDN_PLUGIN_ROOT . 'admin/views/components/footer.php' ); ?>
</div>