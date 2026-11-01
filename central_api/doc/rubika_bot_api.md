# مستندات API بازوی روبیکا (Rubika Bot API)

> **منابع:** botapi.rubika.ir | تحقیقات عملی از GitHub و کتابخانه‌های موجود
> **تاریخ آخرین به‌روزرسانی:** 1404/03/30

---

## اطلاعات پایه

- **آدرس پایه API:** `https://botapi.rubika.ir/v3/{token}/{method}`
- **نسخه فعلی:** v3
- **روش ارسال:** همه درخواست‌ها باید با متد **HTTP POST** باشند
- **فرمت داده:** JSON
- **زبان اصلی مستندات:** فارسی

---

## ساخت بازو

۱. اپلیکیشن روبیکا را باز کنید و با **@BotFather** گفتگو کنید
۲. مراحل ساخت بازو را دنبال کنید و **توکن** منحصربه‌فرد دریافت کنید
۳. توکن را به عنوان کلید احراز هویت در همه فراخوانی‌های API استفاده کنید

---

## دریافت آپدیت‌ها (دو روش)

### ۱. Long Polling — `getUpdates`
- بازو به صورت دوره‌ای (مثلاً هر ۵ ثانیه) درخواست می‌زند
- از `start_id` برای جلوگیری از دریافت رویدادهای تکراری استفاده کنید

### ۲. Webhook — `updateBotEndpoint`
- آدرس سرور خود را ثبت کنید
- روبیکا رویدادها را به صورت خودکار به URL شما ارسال می‌کند
- برای محیط production توصیه می‌شود
- **نکته مهم:** روبیکا دو نوع endpoint جداگانه دارد:
  - یکی برای `receiveUpdate` (پیام‌های معمولی)
  - یکی برای `receiveInlineMessage` (کلیک روی دکمه‌های inline)

---

## متدهای اصلی

| متد | توضیح |
|-----|-------|
| `getMe` | دریافت اطلاعات بازو (نام، آیدی) |
| `getUpdates` | دریافت رویدادهای جدید (long polling) |
| `updateBotEndpoint` | ثبت آدرس webhook |
| `sendMessage` | ارسال پیام متنی |
| `editMessage` / `editMessageText` | ویرایش پیام ارسال‌شده |
| `deleteMessage` | حذف پیام |
| `sendMedia` / `sendFile` | آپلود و ارسال فایل/عکس |
| `getFile` / `downloadFile` | دریافت فایل با file_id |
| `getChat` | دریافت اطلاعات چت/گروه |
| `getChatMember` | دریافت اطلاعات عضو در گروه |

---

## sendMessage — پارامترها

| پارامتر | نوع | توضیح |
|---------|-----|-------|
| `chat_id` | string | شناسه کاربر/گروه/کانال |
| `text` | string | متن پیام |
| `chat_keypad` | object | کیبورد پاسخ (Reply Keyboard) |
| `inline_keypad` | object | دکمه‌های inline متصل به پیام |
| `reply_to_message_id` | string/int | پاسخ به پیام خاص |
| `disable_notification` | bool | ارسال بدون اعلان |

---

## کیبوردها و دکمه‌ها

### ۱. Chat Keypad (Reply Keyboard)
```json
{
  "chat_keypad_type": "New",
  "chat_keypad": {
    "rows": [
      {
        "buttons": [
          {
            "id": "rbtn_1",
            "type": "Simple",
            "button_text": "دکمه نمونه"
          },
          {
            "id": "phone_1",
            "type": "AskMyPhoneNumber",
            "button_text": "اشتراک شماره"
          }
        ]
      }
    ],
    "resize_keyboard": true,
    "one_time_keyboard": false
  }
}
```

**انواع دکمه Chat Keypad:**
| type | توضیح |
|------|-------|
| `Simple` | دکمه ساده متنی |
| `AskMyPhoneNumber` | دریافت شماره تلفن کاربر |
| `AskMyLocation` | دریافت موقعیت مکانی |

### ۲. Inline Keypad (دکمه‌های شیشه‌ای)
```json
{
  "inline_keypad": {
    "rows": [
      {
        "buttons": [
          {
            "id": "cmd_inventory",
            "type": "Simple",
            "button_text": "📦 استعلام موجودی"
          },
          {
            "id": "lnk_1",
            "type": "Link",
            "button_text": "🛒 خرید آنلاین",
            "url": "https://example.com/product"
          }
        ]
      }
    ]
  }
}
```

**انواع دکمه Inline:**
| type | توضیح | فیلدهای اضافه |
|------|-------|---------------|
| `Simple` | دکمه callback — رویداد `receiveInlineMessage` ارسال می‌کند | - |
| `Link` | باز کردن URL | `url` |

> ⚠️ **مهم:** روبیکا از `copy_text`، `switch_inline_query` و `tel:` URL پشتیبانی نمی‌کند.

---

## ساختار Payload دریافتی (Webhook)

### نوع ۱: پیام معمولی + کلیک Reply Keyboard
```json
{
  "update": {
    "type": "NewMessage",
    "chat_id": "b0pHAl0h9V06934a3486284c8ccaad7c",
    "new_message": {
      "message_id": "1799515064256444779",
      "text": "متن پیام یا label دکمه",
      "time": "1781952326",
      "is_edited": false,
      "sender_type": "User",
      "sender_id": "u0pHAl07a34226ad0270ea4118eb31dc",
      "aux_data": {
        "button_id": "rbtn_1",
        "start_id": null
      }
    },
    "update_time": 1781952326
  }
}
```

### نوع ۲: کلیک دکمه Inline (receiveInlineMessage)
```json
{
  "inline_message": {
    "sender_id": "u0QFtn01dd26d72abc5c77b8e116cd79",
    "text": "label دکمه کلیک شده",
    "location": null,
    "aux_data": {
      "start_id": null,
      "button_id": "cmd_inventory"
    },
    "message_id": "204216801381244279",
    "chat_id": "b0QFtabc1I02214b529f1d60c9ce5b08"
  }
}
```

### نوع ۳: StartedBot
```json
{
  "update": {
    "type": "StartedBot",
    "chat_id": "b0pHAl...",
    "new_message": {
      "aux_data": {
        "start_id": "ref_123456",
        "button_id": null
      }
    }
  }
}
```

---

## منطق تشخیص رویداد در کد PHP

```php
$data = json_decode(file_get_contents('php://input'), true);

// کلیک دکمه Inline
if (isset($data['inline_message'])) {
    $button_id  = $data['inline_message']['aux_data']['button_id'];
    $chat_id    = $data['inline_message']['chat_id'];
    $sender_id  = $data['inline_message']['sender_id'];
    $message_id = $data['inline_message']['message_id'];
    // پردازش کلیک...
}

// پیام معمولی یا کلیک Reply Keyboard
elseif (isset($data['update']['new_message'])) {
    $msg = $data['update']['new_message'];
    $button_id = $msg['aux_data']['button_id'] ?? '';
    $chat_id   = $data['update']['chat_id'];
    
    if (!empty($button_id)) {
        // کلیک reply keyboard یا inline (بسته به پیشوند)
    } else {
        $text = $msg['text']; // پیام متنی
    }
}
```

---

## قوانین شناسایی دکمه‌ها در پروژه ویانزا

| پیشوند id | نوع | مثال |
|-----------|-----|------|
| بدون پیشوند خاص (callback_data) | **Inline callback** | `cmd_inventory`, `main_menu` |
| `rbtn_` | Reply keyboard (Simple) | `rbtn_1` |
| `phone_` | Reply keyboard (AskMyPhoneNumber) | `phone_1` |
| `loc_` | Reply keyboard (AskMyLocation) | `loc_1` |
| `lnk_` | Inline Link | `lnk_1` |

---

## محدودیت‌های مهم روبیکا

| قابلیت | وضعیت |
|--------|-------|
| HTML formatting | ❌ پشتیبانی نمی‌شود (باید strip_tags شود) |
| Markdown | ⚠️ محدود |
| `tel:` URL | ❌ پشتیبانی نمی‌شود |
| `copy_text` button | ❌ پشتیبانی نمی‌شود |
| `switch_inline_query` | ❌ پشتیبانی نمی‌شود |
| دکمه در کانال/گروه | ❌ خطای INVALID_INPUT ایجاد می‌کند |
| پرداخت | 📋 مستندسازی نشده |
| Media Group (آلبوم) | ❌ پشتیبانی نمی‌شود |
| answerCallbackQuery | ⚠️ متفاوت از تلگرام |

---

## کتابخانه‌های PHP

| کتابخانه | توضیح |
|----------|-------|
| **RubikaPHP** | کتابخانه PHP شی‌گرا |

---

## کتابخانه‌های Python

| کتابخانه | نصب | توضیح |
|----------|-----|-------|
| **rubka** | `pip install rubka` | شبیه‌ترین به python-telegram-bot |
| **rubpy** | `pip install rubpy` | async، پشتیبانی bot و userbot |
| **Rubigram** | `pip install RubigramClient` | پشتیبانی keyboard، webhook |

---

## لینک‌های مفید

| منبع | URL |
|------|-----|
| مستندات رسمی | https://botapi.rubika.ir |
| مستندات rubpy | https://rubpy.shayan-heidari.ir |
| rubka روی PyPI | https://pypi.org/project/rubka |
